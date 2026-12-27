<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Backup\BackupFailureMessage;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Services\AuditBackupRestoreService;
use Illuminate\Console\Command;
use JsonException;
use Throwable;

final class AuditRestoreCommand extends Command
{
    protected $signature = 'audit:restore
                            {backup : Identifiant UUID de la sauvegarde à restaurer}
                            {--connection= : Connexion Laravel isolée cible}
                            {--files-dir= : Répertoire isolé vide où extraire les fichiers}
                            {--force : Exécute sans demande de confirmation interactive}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Restaure une sauvegarde Audit dans une base et un répertoire isolés';

    public function handle(AuditBackupRestoreService $service): int
    {
        $json = (bool) $this->option('json');
        $backupId = trim((string) $this->argument('backup'));

        if (! BackupObjectLayout::isValidBackupId($backupId)) {
            return $this->errorOutput($json, 'Identifiant de sauvegarde invalide.', 2);
        }

        $connectionOption = $this->option('connection');
        $filesOption = $this->option('files-dir');

        if ($connectionOption !== null && trim((string) $connectionOption) === '') {
            return $this->errorOutput($json, 'Option --connection invalide.', 2);
        }

        if ($filesOption !== null && trim((string) $filesOption) === '') {
            return $this->errorOutput($json, 'Option --files-dir invalide.', 2);
        }

        $authorizedConnection = trim((string) config('audit.backup.restore_connection', 'audit_restore'));

        if ($authorizedConnection === '') {
            return $this->errorOutput($json, 'Connexion de restauration autorisée non configurée.', 2);
        }

        if ($connectionOption !== null && trim((string) $connectionOption) !== $authorizedConnection) {
            return $this->errorOutput(
                $json,
                "Option --connection invalide : seule la connexion autorisée {$authorizedConnection} est acceptée.",
                2,
            );
        }

        $connection = $authorizedConnection;
        $filesDirectory = $filesOption === null
            ? rtrim((string) config('audit.backup.restore_files_dir', storage_path('app/private/restore')), '/\\')
                .DIRECTORY_SEPARATOR.$backupId
                .DIRECTORY_SEPARATOR.'files'
            : trim((string) $filesOption);

        if (! (bool) $this->option('force')) {
            if (! $this->input->isInteractive()) {
                return $this->errorOutput(
                    $json,
                    'Confirmation requise. Utilisez --force pour une exécution non interactive.',
                    1,
                );
            }

            $confirmed = $this->confirm(
                "Confirmer la restauration isolée de la sauvegarde {$backupId} "
                ."vers la connexion {$connection} et le répertoire {$filesDirectory} ?",
                false,
            );

            if (! $confirmed) {
                if ($json) {
                    return $this->errorOutput(true, 'Restauration annulée.', 1);
                }

                $this->warn('Restauration annulée.');

                return self::FAILURE;
            }
        }

        try {
            $result = $service->restore($backupId, $connection, $filesDirectory);
        } catch (Throwable $exception) {
            return $this->errorOutput(
                $json,
                'Restauration de la sauvegarde Audit échouée : '.BackupFailureMessage::reason($exception),
                1,
            );
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                ...$result->toArray(),
            ]);
        }

        $this->info("Restauration isolée terminée : {$result->backupId}");
        $this->line("Connexion cible : {$result->connection}");
        $this->line("Base de données cible : {$result->database}");
        $this->line("Fichiers restaurés : {$result->filesCount}");
        $this->line("Répertoire des fichiers : {$result->filesDirectory}");
        $this->line("Manifeste vérifié : {$result->manifestSha256}");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeJson(array $payload): int
    {
        try {
            $encoded = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException) {
            $this->output->writeln('{"status":"error","error":"Sérialisation JSON impossible."}');

            return 2;
        }

        $this->output->writeln($encoded);

        return self::SUCCESS;
    }

    private function errorOutput(bool $json, string $message, int $exitCode): int
    {
        if ($json) {
            $encoded = json_encode(
                [
                    'status' => 'error',
                    'error' => $message,
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            $this->output->writeln($encoded === false ? '{"status":"error"}' : $encoded);
        } else {
            $this->error($message);
        }

        return $exitCode;
    }
}
