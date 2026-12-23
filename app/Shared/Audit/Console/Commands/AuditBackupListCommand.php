<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Backup\BackupFailureMessage;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Services\AuditBackupVerificationService;
use Illuminate\Console\Command;
use JsonException;
use Throwable;

final class AuditBackupListCommand extends Command
{
    protected $signature = 'audit:backup-list
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Liste les sauvegardes référencées dans l’index signé';

    public function handle(
        AuditBackupVerificationService $service,
        AuditIncidentReporter $incidents,
    ): int {
        $json = (bool) $this->option('json');

        try {
            $index = $service->listBackups();
        } catch (Throwable $exception) {
            $reason = BackupFailureMessage::reason($exception);

            try {
                $incidents->reportCritical(
                    code: AuditIncidentCode::AuditBackupVerificationFailed,
                    action: 'audit.backup.list',
                    summary: "Lecture de l’index des sauvegardes : {$reason}",
                );
            } catch (Throwable) {
                // Le reporteur d'incidents est protégé ; ne jamais masquer l'échec initial.
            }

            return $this->errorOutput($json, 'Lecture de l’index des sauvegardes échouée : '.$reason);
        }

        $entries = $index['entries'];

        if ($json) {
            $backups = [];

            foreach ($entries as $entry) {
                $backups[] = [
                    'backup_id' => $entry['backup_id'],
                    'environment' => $entry['environment'],
                    'created_at_utc' => $entry['created_at_utc'],
                    'completed_at_utc' => $entry['completed_at_utc'],
                    'ciphertext_size' => $entry['ciphertext_size'],
                    'ciphertext_sha256' => $entry['ciphertext_sha256'],
                    'files_count' => $entry['files_count'],
                    'object_key' => $entry['object_key'],
                    'object_version_id' => $entry['object_version_id'],
                    'receipt_key' => $entry['receipt_key'],
                    'receipt_sha256' => $entry['receipt_sha256'],
                ];
            }

            return $this->writeJson([
                'status' => 'success',
                'index_status' => $index['status'],
                'index_published' => $index['status'] === 'published',
                'environment' => $index['environment'],
                'updated_at_utc' => $index['updated_at_utc'],
                'backups' => $backups,
            ]);
        }

        if ($index['status'] === 'absent') {
            $this->info('Aucun index de sauvegardes publié pour cet environnement.');

            return self::SUCCESS;
        }

        if ($entries === []) {
            $this->info('Index publié, aucune sauvegarde référencée.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = [
                $entry['backup_id'],
                $entry['created_at_utc'],
                $entry['completed_at_utc'],
                (string) $entry['files_count'],
                (string) $entry['ciphertext_size'],
                $entry['object_version_id'],
            ];
        }

        $this->table(
            ['Sauvegarde', 'Créée (UTC)', 'Terminée (UTC)', 'Fichiers', 'Taille chiffrée', 'Version S3'],
            $rows,
        );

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

    private function errorOutput(bool $json, string $message): int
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

        return self::FAILURE;
    }
}
