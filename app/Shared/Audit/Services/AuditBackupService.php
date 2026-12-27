<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Backup\BackupArchiveService;
use App\Shared\Audit\Backup\BackupCipher;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFailureMessage;
use App\Shared\Audit\Backup\BackupFileCollector;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Backup\BackupIndexService;
use App\Shared\Audit\Backup\BackupKeyRing;
use App\Shared\Audit\Backup\BackupManifestService;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Backup\BackupReceiptService;
use App\Shared\Audit\Backup\BackupSignedDocument;
use App\Shared\Audit\Backup\BackupState;
use App\Shared\Audit\Backup\BackupStateStore;
use App\Shared\Audit\Contracts\BackupApplicationGate;
use App\Shared\Audit\Contracts\BackupDatabaseDumper;
use App\Shared\Audit\Contracts\BackupStorage;
use App\Shared\Audit\Data\AuditBackupResult;
use App\Shared\Audit\Enums\AuditIncidentCode;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class AuditBackupService
{
    public function __construct(
        private readonly BackupDatabaseDumper $dumper,
        private readonly BackupApplicationGate $applicationGate,
        private readonly BackupStorage $storage,
        private readonly BackupStateStore $stateStore,
        private readonly BackupFileCollector $fileCollector,
        private readonly BackupArchiveService $archives,
        private readonly BackupManifestService $manifests,
        private readonly BackupCipher $cipher,
        private readonly BackupKeyRing $keys,
        private readonly BackupReceiptService $receipts,
        private readonly BackupIndexService $indexes,
        private readonly BackupObjectLayout $layout,
        private readonly AuditIncidentReporter $incidents,
    ) {}

    public function run(): AuditBackupResult
    {
        $backupId = strtolower((string) Str::uuid());
        $initialized = false;
        $lockHandle = null;
        $workingRoot = '';

        try {
            $workingRoot = $this->workingRoot();
            BackupFilesystem::ensurePrivateDirectory($workingRoot);
            $lockHandle = $this->acquireLock($workingRoot);
            BackupFilesystem::assertFreeSpace($workingRoot, (int) config('audit.backup.min_free_bytes', 268_435_456));
            $environment = $this->layout->environment();
            $state = $this->stateStore->initialize($workingRoot, $backupId, $environment);
            $initialized = true;
            $createdAtUtc = (string) $state['created_at_utc'];
            $backupDirectory = $this->stateStore->backupDirectory($workingRoot, $backupId);
            BackupFilesystem::ensurePrivateDirectory($backupDirectory);

            $this->keys->assertReady();
            $paths = $this->configuredPaths();
            $this->fileCollector->preflight($paths, $workingRoot);
            $this->dumper->assertPrerequisites();
            $this->storage->assertVersioningEnabled();

            $captureError = null;
            $paused = false;
            $database = null;
            $files = [];
            $manifestBytes = '';
            $manifest = [];
            $manifestSha256 = '';
            $coherenceLimits = [];

            try {
                $this->applicationGate->pause();
                $paused = true;

                if (! $this->applicationGate->isPaused()) {
                    throw new BackupException('Application non confirmée en pause avant la capture.');
                }

                $coherenceLimits = $this->applicationGate->operationalLimits();

                if ($coherenceLimits !== []) {
                    Log::warning('audit_backup_coherence_limits', [
                        'backup_id' => $backupId,
                        'limits' => $coherenceLimits,
                    ]);
                }

                $dumpPath = $backupDirectory.DIRECTORY_SEPARATOR.'dump.sql';
                $database = $this->dumper->dump($dumpPath);
                $files = $this->fileCollector->collect($paths, $workingRoot);
                $manifestBytes = $this->manifests->build(
                    $backupId,
                    $environment,
                    $createdAtUtc,
                    $database,
                    $files,
                );
                $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);

                if (! is_array($manifest)) {
                    throw new BackupException('Manifeste de sauvegarde illisible.');
                }

                $manifestSha256 = hash('sha256', $manifestBytes);
                $archivePath = $backupDirectory.DIRECTORY_SEPARATOR.'archive.zip';
                $this->archives->create($archivePath, $manifestBytes, $dumpPath, $files);
                $verifiedManifest = $this->archives->verify($archivePath, $manifestSha256);
                $this->manifests->validate($verifiedManifest);
                $manifest = $verifiedManifest;
                $archiveSize = filesize($archivePath);

                if ($archiveSize === false) {
                    throw new BackupException('Taille de l’archive source illisible.');
                }

                $this->stateStore->transition($workingRoot, $backupId, BackupState::SourceReady, [
                    'manifest_sha256' => $manifestSha256,
                    'plaintext_size' => $archiveSize,
                    'files_count' => count($files),
                    'database' => $manifest['database'],
                    'coherence_limits' => $coherenceLimits,
                ]);
            } catch (Throwable $exception) {
                $captureError = $exception;
            } finally {
                if ($paused) {
                    try {
                        $this->applicationGate->resume();
                    } catch (Throwable $resumeException) {
                        if ($captureError === null) {
                            $captureError = $resumeException;
                        } else {
                            Log::warning('audit_backup_resume_secondary_failure', [
                                'backup_id' => $backupId,
                                'initial_exception' => $captureError::class,
                                'resume_exception' => $resumeException::class,
                                'resume_errors' => $this->applicationGate->lastResumeErrors(),
                            ]);
                        }
                    }
                }
            }

            if ($captureError !== null) {
                throw $captureError;
            }

            if (! $this->applicationGate->verifyResumed()) {
                throw new BackupException('Reprise de l’application non confirmée après la capture.');
            }

            $this->stateStore->transition($workingRoot, $backupId, BackupState::ApplicationResumed);

            $archivePath = $backupDirectory.DIRECTORY_SEPARATOR.'archive.zip';
            $encryptedPath = $backupDirectory.DIRECTORY_SEPARATOR.'archive.c2me';
            $masterKeyId = $this->keys->activeMasterKeyId();
            $masterKey = $this->keys->masterKey($masterKeyId);
            $encryption = $this->cipher->encryptFile(
                $archivePath,
                $encryptedPath,
                $backupId,
                $masterKeyId,
                $masterKey,
                hash('sha256', $manifestBytes, true),
            );
            $plaintextSize = (int) filesize($archivePath);
            $manifestSha256 = hash('sha256', $manifestBytes);

            $this->stateStore->transition($workingRoot, $backupId, BackupState::Encrypted, [
                'manifest_sha256' => $manifestSha256,
                'plaintext_size' => $plaintextSize,
                'files_count' => count($files),
                'database' => $manifest['database'],
                'encryption' => [
                    'format' => BackupCipher::MAGIC,
                    'version' => BackupCipher::FORMAT_VERSION,
                    'key_id' => $encryption['key_id'],
                    'frame_size' => $encryption['frame_size'],
                    'frame_count' => $encryption['block_count'],
                    'plaintext_size' => $encryption['plaintext_size'],
                ],
                'ciphertext_size' => $encryption['size'],
                'ciphertext_sha256' => $encryption['sha256'],
            ]);

            $objectKey = $this->layout->objectKey($backupId, $createdAtUtc);
            $objectVersionId = $this->storage->upload($objectKey, $encryptedPath, [
                'sha256' => $encryption['sha256'],
                'backup-id' => $backupId,
                'kind' => 'encrypted-backup',
            ]);

            $this->stateStore->transition($workingRoot, $backupId, BackupState::Uploaded, [
                'object_key' => $objectKey,
                'object_version_id' => $objectVersionId,
            ]);

            $this->storage->assertVersioningEnabled();
            $head = $this->storage->head($objectKey, $objectVersionId);

            if (
                $head['version_id'] !== $objectVersionId
                || $head['size'] !== $encryption['size']
                || $head['sha256_metadata'] === null
                || ! hash_equals($encryption['sha256'], $head['sha256_metadata'])
            ) {
                throw new BackupException('Objet S3 téléversé incohérent après vérification.');
            }

            $remoteObject = $this->storage->streamHash($objectKey, $objectVersionId);

            if (
                $remoteObject['size'] !== $encryption['size']
                || ! hash_equals($encryption['sha256'], $remoteObject['sha256'])
            ) {
                throw new BackupException('Empreinte distante de la sauvegarde incohérente.');
            }

            $this->stateStore->transition($workingRoot, $backupId, BackupState::Verified, [
                'object_verified_at_utc' => BackupObjectLayout::now(),
            ]);

            $completedAtUtc = BackupObjectLayout::now();
            $receiptPayload = [
                'schema' => BackupReceiptService::SCHEMA,
                'backup_id' => $backupId,
                'environment' => $environment,
                'created_at_utc' => $createdAtUtc,
                'completed_at_utc' => $completedAtUtc,
                'manifest_sha256' => $manifestSha256,
                'archive' => [
                    'object_key' => $objectKey,
                    'ciphertext_size' => $encryption['size'],
                    'ciphertext_sha256' => $encryption['sha256'],
                    's3_version_id' => $objectVersionId,
                ],
                'encryption' => [
                    'format' => BackupCipher::MAGIC,
                    'version' => BackupCipher::FORMAT_VERSION,
                    'cipher' => 'AES-256-GCM',
                    'kdf' => 'HKDF-SHA256',
                    'key_id' => $encryption['key_id'],
                    'frame_size' => $encryption['frame_size'],
                    'frame_count' => $encryption['block_count'],
                    'plaintext_size' => $encryption['plaintext_size'],
                ],
                'database' => $manifest['database'],
                'files_count' => count($files),
            ];
            $receiptRaw = $this->receipts->encode($receiptPayload);
            $receiptSha256 = BackupReceiptService::digest($receiptRaw);
            $receiptKey = $this->layout->receiptKey($backupId, $createdAtUtc);
            $receiptPath = $backupDirectory.DIRECTORY_SEPARATOR.'receipt.json';
            $this->writePrivateFile($receiptPath, $receiptRaw);

            try {
                $receiptVersionId = $this->storage->upload($receiptKey, $receiptPath, [
                    'sha256' => $receiptSha256,
                    'backup-id' => $backupId,
                    'kind' => 'receipt',
                ]);
            } finally {
                @unlink($receiptPath);
            }

            $this->verifyPublishedDocument($receiptKey, $receiptVersionId, $receiptRaw, $receiptSha256);

            $indexKey = $this->layout->indexKey();
            $existingIndex = $this->storage->get($indexKey, null, BackupSignedDocument::MAX_BYTES);

            if ($existingIndex === null) {
                $indexPayload = $this->indexes->emptyPayload($completedAtUtc);
            } else {
                $indexPayload = $this->indexes->decode($existingIndex);
            }

            $entry = $this->indexes->entryFromReceipt(
                $receiptPayload,
                $receiptKey,
                $receiptSha256,
                $receiptVersionId,
            );
            $indexPayload = $this->indexes->append($indexPayload, $entry, $completedAtUtc);
            $indexRaw = $this->indexes->encode($indexPayload);
            $indexSha256 = hash('sha256', $indexRaw);
            $indexPath = $backupDirectory.DIRECTORY_SEPARATOR.'index.json';
            $this->writePrivateFile($indexPath, $indexRaw);

            try {
                $indexVersionId = $this->storage->upload($indexKey, $indexPath, [
                    'sha256' => $indexSha256,
                    'backup-id' => $backupId,
                    'kind' => 'index',
                ]);
            } finally {
                @unlink($indexPath);
            }

            $this->verifyPublishedDocument($indexKey, $indexVersionId, $indexRaw, $indexSha256);

            $this->stateStore->transition($workingRoot, $backupId, BackupState::Completed, [
                'completed_at_utc' => $completedAtUtc,
                'receipt_key' => $receiptKey,
                'receipt_sha256' => $receiptSha256,
                'receipt_version_id' => $receiptVersionId,
                'index_key' => $indexKey,
                'index_sha256' => $indexSha256,
                'index_version_id' => $indexVersionId,
            ]);

            return new AuditBackupResult(
                backupId: $backupId,
                environment: $environment,
                state: BackupState::Completed->value,
                createdAtUtc: $createdAtUtc,
                completedAtUtc: $completedAtUtc,
                objectKey: $objectKey,
                objectVersionId: $objectVersionId,
                ciphertextSha256: $encryption['sha256'],
                ciphertextSize: $encryption['size'],
                manifestSha256: $manifestSha256,
                plaintextSize: $encryption['plaintext_size'],
                filesCount: count($files),
                databaseDriver: (string) $manifest['database']['driver'],
                databaseName: (string) $manifest['database']['database'],
                receiptKey: $receiptKey,
                receiptSha256: $receiptSha256,
                receiptVersionId: $receiptVersionId,
                indexKey: $indexKey,
                indexVersionId: $indexVersionId,
                coherenceLimits: $coherenceLimits,
            );
        } catch (Throwable $exception) {
            $reason = BackupFailureMessage::reason($exception);
            $secondaryResumeErrors = $this->applicationGate->lastResumeErrors();
            $resumeSummary = implode('; ', array_map(
                static fn (array $error): string => "{$error['stage']}: {$error['message']}",
                $secondaryResumeErrors,
            ));

            if (
                $secondaryResumeErrors !== []
                && ! str_contains($reason, $resumeSummary)
            ) {
                $reason .= ' Reprise: '.$resumeSummary;
            }

            if ($initialized) {
                try {
                    $this->stateStore->recordError($workingRoot, $backupId, $reason);
                } catch (Throwable) {
                    // L'échec de journalisation locale ne masque pas l'incident principal.
                }
            }

            try {
                $this->incidents->reportCritical(
                    code: AuditIncidentCode::AuditBackupFailed,
                    action: 'audit.backup',
                    summary: "Sauvegarde {$backupId} : {$reason}",
                );
            } catch (Throwable) {
                // Le reporteur d'incidents est déjà protégé ; ne jamais masquer l'échec initial.
            }

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Échec de la sauvegarde Audit.', 0, $exception);
        } finally {
            if ($initialized) {
                try {
                    BackupFilesystem::cleanBackupDirectory($this->stateStore->backupDirectory($workingRoot, $backupId));
                } catch (Throwable $cleanupException) {
                    Log::warning('audit_backup_cleanup_failed', [
                        'backup_id' => $backupId,
                        'exception_class' => $cleanupException::class,
                    ]);
                }
            }

            if (is_resource($lockHandle)) {
                @flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    private function workingRoot(): string
    {
        $configured = config('audit.backup.working_dir');
        $path = is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : storage_path('app/private/backup-work');

        if (! BackupFilesystem::isAbsolutePath($path)) {
            throw new BackupException('Le répertoire de travail de sauvegarde doit être un chemin absolu.');
        }

        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        if ($normalized === '' || $normalized === '/' || preg_match('/^[A-Za-z]:$/', $normalized) === 1) {
            throw new BackupException('Répertoire de travail de sauvegarde invalide.');
        }

        return $path;
    }

    /**
     * @return list<string>
     */
    private function configuredPaths(): array
    {
        $paths = config('audit.backup.include_paths');

        if (! is_array($paths) || $paths === []) {
            throw new BackupException('Aucun chemin de fichiers métier explicitement autorisé.');
        }

        $normalized = [];

        foreach ($paths as $path) {
            if (! is_string($path) || trim($path) === '') {
                throw new BackupException('Chemin de sauvegarde configuré invalide.');
            }

            $normalized[] = trim($path);
        }

        return $normalized;
    }

    /**
     * @return resource
     */
    private function acquireLock(string $workingRoot)
    {
        $lockPath = rtrim($workingRoot, '/\\').DIRECTORY_SEPARATOR.'.audit-backup.lock';
        $handle = fopen($lockPath, 'c+');

        if ($handle === false) {
            throw new BackupException('Ouverture du verrou de sauvegarde impossible.');
        }

        @chmod($lockPath, 0600);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new BackupException('Une sauvegarde Audit est déjà en cours.');
        }

        return $handle;
    }

    private function writePrivateFile(string $path, string $contents): void
    {
        if (file_exists($path)) {
            throw new BackupException('Fichier temporaire déjà présent.');
        }

        $handle = fopen($path, 'xb');

        if ($handle === false) {
            throw new BackupException('Écriture du fichier temporaire impossible.');
        }

        try {
            $written = 0;

            while ($written < strlen($contents)) {
                $count = fwrite($handle, substr($contents, $written));

                if ($count === false || $count === 0) {
                    throw new BackupException('Écriture du fichier temporaire impossible.');
                }

                $written += $count;
            }

            fflush($handle);
        } finally {
            fclose($handle);
            @chmod($path, 0600);
        }
    }

    private function verifyPublishedDocument(
        string $key,
        string $versionId,
        string $expectedRaw,
        string $expectedSha256,
    ): void {
        if (trim($versionId) === '') {
            throw new BackupException('Version S3 absente après publication.');
        }

        $head = $this->storage->head($key, $versionId);

        if (
            $head['version_id'] !== $versionId
            || $head['size'] !== strlen($expectedRaw)
            || $head['sha256_metadata'] === null
            || ! hash_equals($expectedSha256, $head['sha256_metadata'])
        ) {
            throw new BackupException('Document publié incohérent après téléversement.');
        }

        $remote = $this->storage->get($key, $versionId, strlen($expectedRaw) + 1);

        if ($remote === null || ! hash_equals($expectedRaw, $remote)) {
            throw new BackupException('Contenu publié incohérent après téléversement.');
        }
    }
}
