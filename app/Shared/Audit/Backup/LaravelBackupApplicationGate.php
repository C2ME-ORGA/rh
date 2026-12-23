<?php

namespace App\Shared\Audit\Backup;

use App\Shared\Audit\Contracts\BackupApplicationGate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

final class LaravelBackupApplicationGate implements BackupApplicationGate
{
    private bool $paused = false;

    private bool $activatedMaintenance = false;

    private bool $pauseCommandsExecuted = false;

    /**
     * @var list<array{stage: string, message: string}>
     */
    private array $lastResumeErrors = [];

    public function pause(): void
    {
        if ($this->paused || app()->isDownForMaintenance()) {
            throw new BackupException('Application déjà en maintenance ou en cours de mise en pause.');
        }

        $this->lastResumeErrors = [];
        $this->activateMaintenance();

        $ranPauseCommands = false;

        try {
            $pauseCommands = $this->commands('worker_pause_commands');

            foreach ($pauseCommands as $command) {
                $this->runWorkerCommand($command);
                $ranPauseCommands = true;
            }

            $this->pauseCommandsExecuted = $ranPauseCommands;
            $stopCheckCommands = $this->commands('worker_stop_check_commands');

            foreach ($stopCheckCommands as $command) {
                $this->runWorkerCommand($command);
            }

            $this->paused = true;
        } catch (Throwable $exception) {
            $secondaryErrors = $this->rollbackPause($ranPauseCommands);
            $this->lastResumeErrors = [...$this->lastResumeErrors, ...$secondaryErrors];
            $this->logResumeErrors($secondaryErrors, 'pause_rollback');

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Mise en pause de l’application impossible.', 0, $exception);
        }
    }

    public function resume(): void
    {
        $this->lastResumeErrors = [];
        $errors = [];
        $maintenanceErrors = $this->deactivateMaintenance();

        if ($maintenanceErrors !== []) {
            $errors = [...$errors, ...$maintenanceErrors];

            if ($this->pauseCommandsExecuted) {
                $errors[] = [
                    'stage' => 'worker_resume_skipped',
                    'message' => 'Reprise des workers non tentée avant désactivation complète du mode maintenance.',
                ];
            }

            $this->lastResumeErrors = $errors;
            $this->paused = true;
            $this->logResumeErrors($errors, 'resume');

            throw new BackupException('Reprise de la sauvegarde incomplète : '.$this->formatErrors($errors));
        }

        try {
            $resumeCommands = $this->commands('worker_resume_commands');

            if ($this->pauseCommandsExecuted && $resumeCommands === []) {
                throw new BackupException('Aucune commande de reprise des workers configurée après une pause.');
            }

            foreach ($resumeCommands as $command) {
                try {
                    $this->runWorkerCommand($command);
                } catch (Throwable $exception) {
                    $errors[] = [
                        'stage' => 'worker_resume',
                        'message' => $this->safeFailureMessage($exception),
                    ];
                }
            }

            $resumeCheckCommands = $this->commands('worker_resume_check_commands');

            foreach ($resumeCheckCommands as $command) {
                try {
                    $this->runWorkerCommand($command);
                } catch (Throwable $exception) {
                    $errors[] = [
                        'stage' => 'worker_resume_check',
                        'message' => $this->safeFailureMessage($exception),
                    ];
                }
            }
        } catch (Throwable $exception) {
            $errors[] = [
                'stage' => 'worker_resume_config',
                'message' => $this->safeFailureMessage($exception),
            ];
        }

        if ($errors !== []) {
            $this->lastResumeErrors = $errors;
            $this->paused = true;
            $this->logResumeErrors($errors, 'resume');

            throw new BackupException('Reprise de la sauvegarde incomplète : '.$this->formatErrors($errors));
        }

        $this->paused = false;
        $this->pauseCommandsExecuted = false;
        $this->activatedMaintenance = false;
    }

    public function verifyResumed(): bool
    {
        return ! $this->paused && ! app()->isDownForMaintenance();
    }

    public function isPaused(): bool
    {
        return $this->paused || app()->isDownForMaintenance();
    }

    public function operationalLimits(): array
    {
        $limits = [
            'Les requêtes HTTP déjà en cours ne sont pas arrêtées ni drainées automatiquement par le mode maintenance.',
            'La suspension du scheduler et les écrivains externes ne sont pas contrôlés par cette porte de capture.',
            'Les commandes de contrôle des workers sont déclaratives : leur code de sortie ne prouve pas l’état réel des processus.',
        ];

        $this->appendMissingCommandLimits($limits, 'worker_pause_commands', 'Aucune commande de pause des workers configurée.');
        $this->appendMissingCommandLimits($limits, 'worker_stop_check_commands', 'Aucune commande de vérification d’arrêt des workers configurée.');
        $this->appendMissingCommandLimits($limits, 'worker_resume_check_commands', 'Aucune commande de vérification de reprise des workers configurée.');

        return array_values(array_unique($limits));
    }

    public function lastResumeErrors(): array
    {
        return $this->lastResumeErrors;
    }

    private function activateMaintenance(): void
    {
        try {
            app()->maintenanceMode()->activate([
                'retry' => 60,
            ]);

            if (! $this->maintenanceActive()) {
                throw new BackupException('Activation du mode maintenance impossible.');
            }

            $this->activatedMaintenance = true;
        } catch (Throwable $exception) {
            $secondaryErrors = $this->deactivateMaintenance();
            $this->lastResumeErrors = $secondaryErrors;
            $this->logResumeErrors($secondaryErrors, 'activation_rollback');

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Activation du mode maintenance impossible.', 0, $exception);
        }
    }

    /**
     * @return list<array{stage: string, message: string}>
     */
    private function rollbackPause(bool $ranPauseCommands): array
    {
        $errors = $this->deactivateMaintenance();

        if ($errors !== []) {
            if ($ranPauseCommands) {
                $errors[] = [
                    'stage' => 'worker_resume_skipped',
                    'message' => 'Reprise des workers non tentée avant désactivation complète du mode maintenance.',
                ];
            }

            $this->paused = true;

            return $errors;
        }

        if ($ranPauseCommands) {
            try {
                $resumeCommands = $this->commands('worker_resume_commands');

                foreach ($resumeCommands as $command) {
                    try {
                        $this->runWorkerCommand($command);
                    } catch (Throwable $exception) {
                        $errors[] = [
                            'stage' => 'worker_resume',
                            'message' => $this->safeFailureMessage($exception),
                        ];
                    }
                }
            } catch (Throwable $exception) {
                $errors[] = [
                    'stage' => 'worker_resume_config',
                    'message' => $this->safeFailureMessage($exception),
                ];
            }
        }

        if ($errors === []) {
            $this->paused = false;
            $this->pauseCommandsExecuted = false;

            return [];
        }

        $this->paused = true;

        return $errors;
    }

    /**
     * Tente uniquement la désactivation du mode maintenance et retourne les
     * erreurs secondaires éventuelles sans masquer l'erreur principale.
     *
     * @return list<array{stage: string, message: string}>
     */
    private function deactivateMaintenance(): array
    {
        if (! $this->activatedMaintenance) {
            return [];
        }

        try {
            app()->maintenanceMode()->deactivate();

            if ($this->maintenanceActive()) {
                throw new BackupException('Désactivation du mode maintenance impossible.');
            }

            $this->activatedMaintenance = false;

            return [];
        } catch (Throwable $exception) {
            return [[
                'stage' => 'maintenance_deactivation',
                'message' => $this->safeFailureMessage($exception),
            ]];
        }
    }

    /**
     * @param  list<string>  $limits
     */
    private function appendMissingCommandLimits(array &$limits, string $configKey, string $message): void
    {
        try {
            $commands = $this->commands($configKey);
        } catch (Throwable) {
            $limits[] = "Configuration invalide pour {$configKey}.";

            return;
        }

        if ($commands === []) {
            $limits[] = $message;
        }
    }

    private function maintenanceActive(): bool
    {
        return app()->isDownForMaintenance();
    }

    /**
     * @return list<string>
     */
    private function commands(string $configKey): array
    {
        $value = config("audit.backup.{$configKey}");

        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                throw new BackupException("Configuration de commandes workers invalide ({$configKey}).");
            }

            $value = $decoded;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw new BackupException("Configuration de commandes workers invalide ({$configKey}).");
        }

        $commands = [];

        foreach ($value as $command) {
            if (! is_string($command) || trim($command) === '') {
                throw new BackupException("Configuration de commandes workers invalide ({$configKey}).");
            }

            $commands[] = trim($command);
        }

        return $commands;
    }

    private function runWorkerCommand(string $command): void
    {
        $process = Process::fromShellCommandline($command, base_path());
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new BackupException('Échec d’une commande de gestion des workers.');
        }
    }

    private function safeFailureMessage(Throwable $exception): string
    {
        if ($exception instanceof BackupException) {
            $message = trim($exception->getMessage());

            if ($message !== '' && preg_match('//u', $message) === 1) {
                return mb_substr($message, 0, 240);
            }
        }

        return 'Erreur technique ('.class_basename($exception).').';
    }

    /**
     * @param  list<array{stage: string, message: string}>  $errors
     */
    private function formatErrors(array $errors): string
    {
        return implode(' ; ', array_map(
            static fn (array $error): string => "{$error['stage']}: {$error['message']}",
            $errors,
        ));
    }

    /**
     * @param  list<array{stage: string, message: string}>  $errors
     */
    private function logResumeErrors(array $errors, string $context): void
    {
        if ($errors === []) {
            return;
        }

        Log::warning('audit_backup_gate_resume_errors', [
            'context' => $context,
            'errors' => $errors,
        ]);
    }
}
