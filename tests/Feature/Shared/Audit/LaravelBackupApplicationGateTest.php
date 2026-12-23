<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Backup\LaravelBackupApplicationGate;
use Illuminate\Support\Str;
use Tests\TestCase;

class LaravelBackupApplicationGateTest extends TestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if (app()->isDownForMaintenance()) {
            app()->maintenanceMode()->deactivate();
        }

        if ($this->directory !== null) {
            try {
                BackupFilesystem::deleteTree($this->directory);
            } catch (\Throwable) {
                // Nettoyage de test best-effort.
            }
        }

        parent::tearDown();
    }

    public function test_pause_and_resume_manage_maintenance_mode(): void
    {
        $gate = new LaravelBackupApplicationGate;

        $this->assertTrue($gate->verifyResumed());
        $this->assertFalse($gate->isPaused());

        $gate->pause();
        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertTrue($gate->isPaused());
        $this->assertFalse($gate->verifyResumed());

        $gate->resume();
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse($gate->isPaused());
        $this->assertTrue($gate->verifyResumed());
    }

    public function test_preexisting_maintenance_is_refused_and_never_disabled(): void
    {
        app()->maintenanceMode()->activate(['retry' => 60]);
        $gate = new LaravelBackupApplicationGate;

        $this->assertTrue(app()->isDownForMaintenance());

        try {
            $gate->pause();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('déjà en maintenance', $exception->getMessage());
        }

        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertFalse($gate->verifyResumed());
    }

    public function test_maintenance_is_activated_before_workers_pause_and_deactivated_before_workers_resume(): void
    {
        $log = $this->initializeRecorder();
        config()->set([
            'audit.backup.worker_pause_commands' => json_encode([$this->command($log, 'pause')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_stop_check_commands' => json_encode([$this->command($log, 'stop_check')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_resume_commands' => json_encode([$this->command($log, 'resume')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_resume_check_commands' => json_encode([$this->command($log, 'resume_check')], JSON_THROW_ON_ERROR),
        ]);

        $gate = new LaravelBackupApplicationGate;
        $gate->pause();

        $this->assertSame([
            'pause:down',
            'stop_check:down',
        ], $this->lines($log));
        $this->assertTrue(app()->isDownForMaintenance());
        $this->assertTrue($gate->isPaused());

        $gate->resume();

        $this->assertSame([
            'pause:down',
            'stop_check:down',
            'resume:up',
            'resume_check:up',
        ], $this->lines($log));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertTrue($gate->verifyResumed());
        $this->assertSame([], $gate->lastResumeErrors());
        $this->assertNotEmpty($gate->operationalLimits());
    }

    public function test_invalid_pause_command_configuration_is_rolled_back_without_leaving_maintenance(): void
    {
        config()->set('audit.backup.worker_pause_commands', '{invalide');
        $gate = new LaravelBackupApplicationGate;

        try {
            $gate->pause();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Configuration de commandes workers invalide', $exception->getMessage());
        }

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertTrue($gate->verifyResumed());
        $this->assertSame([], $gate->lastResumeErrors());
    }

    public function test_invalid_stop_check_or_failed_stop_check_rolls_back_workers_after_maintenance(): void
    {
        $log = $this->initializeRecorder();
        config()->set([
            'audit.backup.worker_pause_commands' => json_encode([$this->command($log, 'pause')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_resume_commands' => json_encode([$this->command($log, 'resume')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_stop_check_commands' => '{invalide',
        ]);

        $gate = new LaravelBackupApplicationGate;

        try {
            $gate->pause();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Configuration de commandes workers invalide', $exception->getMessage());
        }

        $this->assertSame(['pause:down', 'resume:up'], $this->lines($log));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertTrue($gate->verifyResumed());
        $this->assertSame([], $gate->lastResumeErrors());

        @unlink($log);
        file_put_contents($log, '');
        config()->set([
            'audit.backup.worker_stop_check_commands' => json_encode([$this->command($log, 'stop_check', 1)], JSON_THROW_ON_ERROR),
        ]);

        $gate = new LaravelBackupApplicationGate;

        try {
            $gate->pause();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Échec d’une commande de gestion des workers', $exception->getMessage());
        }

        $this->assertSame(['pause:down', 'stop_check:down', 'resume:up'], $this->lines($log));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertTrue($gate->verifyResumed());
        $this->assertSame([], $gate->lastResumeErrors());
    }

    public function test_invalid_resume_configuration_deactivates_maintenance_and_reports_secondary_error(): void
    {
        $log = $this->initializeRecorder();
        config()->set([
            'audit.backup.worker_pause_commands' => json_encode([$this->command($log, 'pause')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_resume_commands' => '{invalide',
        ]);

        $gate = new LaravelBackupApplicationGate;
        $gate->pause();
        $this->assertTrue(app()->isDownForMaintenance());

        try {
            $gate->resume();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Reprise de la sauvegarde incomplète', $exception->getMessage());
            $this->assertStringContainsString('worker_resume_config', $exception->getMessage());
        }

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse($gate->verifyResumed());
        $this->assertTrue($gate->isPaused());
        $errors = $gate->lastResumeErrors();
        $this->assertCount(1, $errors);
        $this->assertSame('worker_resume_config', $errors[0]['stage']);
        $this->assertStringContainsString('Configuration de commandes workers invalide', $errors[0]['message']);
        $this->assertSame(['pause:down'], $this->lines($log));
    }

    public function test_failed_resume_command_does_not_claim_success_and_can_be_retried_after_maintenance_is_off(): void
    {
        $log = $this->initializeRecorder();
        config()->set([
            'audit.backup.worker_pause_commands' => json_encode([$this->command($log, 'pause')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_resume_commands' => json_encode([$this->command($log, 'resume_failed', 1)], JSON_THROW_ON_ERROR),
        ]);

        $gate = new LaravelBackupApplicationGate;
        $gate->pause();

        try {
            $gate->resume();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('worker_resume', $exception->getMessage());
        }

        $this->assertSame(['pause:down', 'resume_failed:up'], $this->lines($log));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse($gate->verifyResumed());
        $this->assertSame('worker_resume', $gate->lastResumeErrors()[0]['stage']);

        config()->set(
            'audit.backup.worker_resume_commands',
            json_encode([$this->command($log, 'resume')], JSON_THROW_ON_ERROR),
        );
        $gate->resume();

        $this->assertSame(['pause:down', 'resume_failed:up', 'resume:up'], $this->lines($log));
        $this->assertTrue($gate->verifyResumed());
        $this->assertSame([], $gate->lastResumeErrors());
    }

    public function test_rollback_preserves_initial_pause_error_and_records_secondary_resume_error(): void
    {
        $log = $this->initializeRecorder();
        config()->set([
            'audit.backup.worker_pause_commands' => json_encode([$this->command($log, 'pause')], JSON_THROW_ON_ERROR),
            'audit.backup.worker_stop_check_commands' => json_encode([$this->command($log, 'stop_check', 1)], JSON_THROW_ON_ERROR),
            'audit.backup.worker_resume_commands' => json_encode([$this->command($log, 'resume', 1)], JSON_THROW_ON_ERROR),
        ]);

        $gate = new LaravelBackupApplicationGate;

        try {
            $gate->pause();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Échec d’une commande de gestion des workers', $exception->getMessage());
        }

        $this->assertSame(['pause:down', 'stop_check:down', 'resume:up'], $this->lines($log));
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertFalse($gate->verifyResumed());
        $errors = $gate->lastResumeErrors();
        $this->assertCount(1, $errors);
        $this->assertSame('worker_resume', $errors[0]['stage']);
    }

    public function test_operational_limits_signal_missing_controls_and_inherent_limitations(): void
    {
        $gate = new LaravelBackupApplicationGate;
        $limits = implode(' ', $gate->operationalLimits());

        $this->assertStringContainsString('requêtes HTTP déjà en cours', $limits);
        $this->assertStringContainsString('scheduler', $limits);
        $this->assertStringContainsString('Aucune commande de pause des workers', $limits);
        $this->assertStringContainsString('Aucune commande de vérification d’arrêt', $limits);
        $this->assertStringContainsString('Aucune commande de vérification de reprise', $limits);
    }

    private function initializeRecorder(): string
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-gate-'.Str::random(12);
        BackupFilesystem::ensurePrivateDirectory($this->directory);
        $log = $this->directory.DIRECTORY_SEPARATOR.'events.log';
        file_put_contents($log, '');
        $script = $this->directory.DIRECTORY_SEPARATOR.'record.php';
        $maintenanceFile = storage_path('framework/down');
        $content = '<?php'
            .' $log = $argv[1]; $event = $argv[2]; $down = is_file($argv[3]) ? "down" : "up";'
            .' $code = isset($argv[4]) ? (int) $argv[4] : 0;'
            .' file_put_contents($log, $event.":".$down."\n", FILE_APPEND);'
            .' exit($code);';
        file_put_contents($script, $content);
        $this->recorderScript = $script;
        $this->recorderMaintenance = $maintenanceFile;

        return $log;
    }

    private string $recorderScript = '';

    private string $recorderMaintenance = '';

    private function command(string $log, string $event, int $exitCode = 0): string
    {
        return implode(' ', [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->recorderScript),
            escapeshellarg($log),
            escapeshellarg($event),
            escapeshellarg($this->recorderMaintenance),
            (string) $exitCode,
        ]);
    }

    /**
     * @return list<string>
     */
    private function lines(string $path): array
    {
        $content = file_get_contents($path);
        $lines = $content === false ? [] : array_values(array_filter(explode("\n", trim($content))));

        return array_map('strval', $lines);
    }
}
