<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Backup\BackupArchiveService;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFailureMessage;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Backup\BackupRestoreTargetGuard;
use App\Shared\Audit\Contracts\BackupDatabaseRestorer;
use App\Shared\Audit\Data\AuditBackupRestoreResult;
use App\Shared\Audit\Enums\AuditIncidentCode;
use Throwable;

final class AuditBackupRestoreService
{
    public function __construct(
        private readonly AuditBackupVerificationService $verification,
        private readonly BackupDatabaseRestorer $restorer,
        private readonly BackupArchiveService $archives,
        private readonly BackupRestoreTargetGuard $targetGuard,
        private readonly AuditIncidentReporter $incidents,
    ) {}

    public function restore(
        string $backupId,
        ?string $connectionName = null,
        ?string $explicitFilesDirectory = null,
    ): AuditBackupRestoreResult {
        $verified = null;

        try {
            $backupId = (new BackupObjectLayout)->assertBackupId($backupId);
            $authorizedConnection = trim((string) config('audit.backup.restore_connection', 'audit_restore'));

            if ($authorizedConnection === '') {
                throw new BackupException('Connexion de restauration autorisée non configurée.');
            }

            $connection = $connectionName === null
                ? $authorizedConnection
                : trim($connectionName);

            if ($connection === '' || $connection !== $authorizedConnection) {
                throw new BackupException(
                    "Connexion de restauration non autorisée : seule la connexion {$authorizedConnection} configurée dans audit.backup.restore_connection est acceptée.",
                );
            }

            $target = $this->restorer->assertTargetAvailable($connection);
            $workingRoot = $this->workingRoot();
            $filesDirectory = $this->targetGuard->resolveFilesDirectory(
                $explicitFilesDirectory,
                $backupId,
                $workingRoot,
            );

            $verified = $this->verification->verify($backupId);
            $target = $this->restorer->assertTargetAvailable($connection);
            $sqlPath = $verified->workingDirectory.DIRECTORY_SEPARATOR.'restore.sql';

            /** @var array{size: int, sha256: string} $database */
            $database = $verified->manifest['database'];
            $this->archives->extractDump(
                $verified->archivePath,
                $sqlPath,
                $database['size'],
                $database['sha256'],
            );
            $this->restorer->restore($sqlPath, $connection);
            $this->restorer->assertRestoredAuditLog($connection);
            $this->archives->extractFiles($verified->archivePath, $verified->manifest, $filesDirectory);

            return new AuditBackupRestoreResult(
                backupId: $backupId,
                connection: $connection,
                database: (string) $target['database'],
                filesDirectory: $filesDirectory,
                filesCount: $verified->filesCount,
                manifestSha256: $verified->manifestSha256,
            );
        } catch (Throwable $exception) {
            $reason = BackupFailureMessage::reason($exception);

            try {
                $this->incidents->reportCritical(
                    code: AuditIncidentCode::AuditBackupRestoreFailed,
                    action: 'audit.restore',
                    summary: "Restauration {$backupId} : {$reason}",
                );
            } catch (Throwable) {
                // Ne jamais masquer l'échec initial de restauration.
            }

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Échec de la restauration Audit.', 0, $exception);
        } finally {
            if ($verified !== null) {
                try {
                    $this->verification->cleanup($verified);
                } catch (Throwable) {
                    // Nettoyage best-effort du répertoire temporaire de vérification.
                }
            }
        }
    }

    private function workingRoot(): string
    {
        $configured = config('audit.backup.working_dir');
        $path = is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : storage_path('app/private/backup-work');

        if (! str_starts_with($path, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/', $path) !== 1) {
            throw new BackupException('Le répertoire de travail de sauvegarde doit être un chemin absolu.');
        }

        return $path;
    }
}
