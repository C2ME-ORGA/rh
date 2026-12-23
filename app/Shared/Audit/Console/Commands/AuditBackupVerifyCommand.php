<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Backup\BackupFailureMessage;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Data\AuditVerifiedBackup;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Services\AuditBackupVerificationService;
use Illuminate\Console\Command;
use JsonException;
use Throwable;

final class AuditBackupVerifyCommand extends Command
{
    protected $signature = 'audit:backup-verify
                            {backup : Identifiant UUID de la sauvegarde à vérifier}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Vérifie intégralement une sauvegarde signée et son objet S3';

    public function handle(
        AuditBackupVerificationService $service,
        AuditIncidentReporter $incidents,
    ): int {
        $json = (bool) $this->option('json');
        $backupId = trim((string) $this->argument('backup'));

        if (! BackupObjectLayout::isValidBackupId($backupId)) {
            return $this->errorOutput($json, 'Identifiant de sauvegarde invalide.', 2);
        }

        $verified = null;

        try {
            $verified = $service->verify($backupId);
            $summary = $verified->toArray();

            if ($json) {
                return $this->writeJson([
                    'status' => 'success',
                    ...$summary,
                ]);
            }

            $this->info("Sauvegarde Audit vérifiée : {$verified->backupId}");
            $this->line("Environnement : {$verified->environment}");
            $this->line("Base de données : {$verified->databaseDriver} / {$verified->databaseName}");
            $this->line("Fichiers métier : {$verified->filesCount}");
            $this->line("Objet S3 : {$verified->objectKey} (version {$verified->objectVersionId})");
            $this->line("Empreinte chiffrée : {$verified->ciphertextSha256}");
            $this->line("Empreinte du manifeste : {$verified->manifestSha256}");
            $this->line("Reçu signé : {$verified->receiptKey}");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $reason = BackupFailureMessage::reason($exception);

            try {
                $incidents->reportCritical(
                    code: AuditIncidentCode::AuditBackupVerificationFailed,
                    action: 'audit.backup.verify',
                    summary: "Vérification de la sauvegarde {$backupId} : {$reason}",
                );
            } catch (Throwable) {
                // Le reporteur d'incidents est protégé ; ne jamais masquer l'échec initial.
            }

            return $this->errorOutput(
                $json,
                'Vérification de la sauvegarde Audit échouée : '.$reason,
                1,
            );
        } finally {
            if ($verified instanceof AuditVerifiedBackup) {
                try {
                    $service->cleanup($verified);
                } catch (Throwable) {
                    // Le nettoyage temporaire ne remet pas en cause la vérification réussie.
                }
            }
        }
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
