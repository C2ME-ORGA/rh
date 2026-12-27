<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Backup\BackupArchiveService;
use App\Shared\Audit\Backup\BackupArrayComparator;
use App\Shared\Audit\Backup\BackupCipher;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Backup\BackupIndexService;
use App\Shared\Audit\Backup\BackupKeyRing;
use App\Shared\Audit\Backup\BackupManifestService;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Backup\BackupReceiptService;
use App\Shared\Audit\Backup\BackupSignedDocument;
use App\Shared\Audit\Contracts\BackupStorage;
use App\Shared\Audit\Data\AuditVerifiedBackup;
use Throwable;

final class AuditBackupVerificationService
{
    public function __construct(
        private readonly BackupStorage $storage,
        private readonly BackupObjectLayout $layout,
        private readonly BackupIndexService $indexes,
        private readonly BackupReceiptService $receipts,
        private readonly BackupArchiveService $archives,
        private readonly BackupManifestService $manifests,
        private readonly BackupCipher $cipher,
        private readonly BackupKeyRing $keys,
    ) {}

    /**
     * @return array{
     *     status: 'absent'|'published',
     *     schema: string,
     *     environment: string,
     *     updated_at_utc: ?string,
     *     entries: list<array<string, mixed>>
     * }
     */
    public function listBackups(): array
    {
        $this->storage->assertVersioningEnabled();
        $raw = $this->storage->get($this->layout->indexKey(), null, BackupSignedDocument::MAX_BYTES);

        if ($raw === null) {
            return [
                'status' => 'absent',
                'schema' => BackupIndexService::SCHEMA,
                'environment' => $this->layout->environment(),
                'updated_at_utc' => null,
                'entries' => [],
            ];
        }

        $index = $this->indexes->decode($raw);

        return [
            'status' => 'published',
            'schema' => $index['schema'],
            'environment' => $index['environment'],
            'updated_at_utc' => $index['updated_at_utc'],
            'entries' => $index['entries'],
        ];
    }

    public function verify(string $backupId): AuditVerifiedBackup
    {
        $backupId = $this->layout->assertBackupId($backupId);
        $environment = $this->layout->environment();
        $this->storage->assertVersioningEnabled();
        $indexRaw = $this->storage->get($this->layout->indexKey(), null, BackupSignedDocument::MAX_BYTES);

        if ($indexRaw === null) {
            throw new BackupException('Index des sauvegardes introuvable.');
        }

        $index = $this->indexes->decode($indexRaw);
        $entry = null;

        foreach ($index['entries'] as $candidate) {
            if (($candidate['backup_id'] ?? null) === $backupId) {
                $entry = $candidate;
                break;
            }
        }

        if ($entry === null) {
            throw new BackupException('Sauvegarde absente de l’index signé.');
        }

        $receiptRaw = $this->storage->get(
            $entry['receipt_key'],
            $entry['receipt_version_id'],
            BackupSignedDocument::MAX_BYTES,
        );

        if ($receiptRaw === null) {
            throw new BackupException('Reçu de sauvegarde introuvable dans le stockage.');
        }

        $receiptDigest = hash('sha256', $receiptRaw);

        if (! hash_equals($entry['receipt_sha256'], $receiptDigest)) {
            throw new BackupException('Empreinte du reçu incohérente avec l’index.');
        }

        $receipt = $this->receipts->decode($receiptRaw);

        if (
            $receipt['backup_id'] !== $backupId
            || $receipt['environment'] !== $environment
            || $receipt['created_at_utc'] !== $entry['created_at_utc']
            || $receipt['completed_at_utc'] !== $entry['completed_at_utc']
            || $receipt['archive']['object_key'] !== $entry['object_key']
            || $receipt['archive']['s3_version_id'] !== $entry['object_version_id']
            || $receipt['archive']['ciphertext_size'] !== $entry['ciphertext_size']
            || ! hash_equals($entry['ciphertext_sha256'], $receipt['archive']['ciphertext_sha256'])
            || ! hash_equals($entry['manifest_sha256'], $receipt['manifest_sha256'])
            || $receipt['encryption']['plaintext_size'] !== $entry['plaintext_size']
            || $receipt['files_count'] !== $entry['files_count']
            || $entry['receipt_key'] !== $this->layout->receiptKey($backupId, $entry['created_at_utc'])
        ) {
            throw new BackupException('Reçu incohérent avec l’entrée d’index.');
        }

        $this->storage->assertVersioningEnabled();
        $head = $this->storage->head($entry['object_key'], $entry['object_version_id']);

        if (
            $head['version_id'] !== $entry['object_version_id']
            || $head['size'] !== $receipt['archive']['ciphertext_size']
            || $head['sha256_metadata'] === null
            || ! hash_equals($receipt['archive']['ciphertext_sha256'], $head['sha256_metadata'])
        ) {
            throw new BackupException('Objet S3 incohérent avec le reçu.');
        }

        $remoteObject = $this->storage->streamHash($entry['object_key'], $entry['object_version_id']);

        if (
            $remoteObject['size'] !== $receipt['archive']['ciphertext_size']
            || ! hash_equals($receipt['archive']['ciphertext_sha256'], $remoteObject['sha256'])
        ) {
            throw new BackupException('Empreinte distante incohérente avec le reçu.');
        }

        $workingRoot = $this->workingRoot();
        BackupFilesystem::ensurePrivateDirectory($workingRoot);
        BackupFilesystem::assertFreeSpace($workingRoot, (int) config('audit.backup.min_free_bytes', 268_435_456));
        $tempDirectory = rtrim($workingRoot, '/\\').DIRECTORY_SEPARATOR.'verify-'.$backupId.'-'.bin2hex(random_bytes(6));
        BackupFilesystem::ensurePrivateDirectory($tempDirectory);

        try {
            $encryptedPath = $tempDirectory.DIRECTORY_SEPARATOR.'archive.c2me';
            $this->storage->download($entry['object_key'], $encryptedPath, $entry['object_version_id']);
            $downloadedSize = filesize($encryptedPath);
            $downloadedHash = hash_file('sha256', $encryptedPath);

            if (
                $downloadedSize !== $receipt['archive']['ciphertext_size']
                || $downloadedHash === false
                || ! hash_equals($receipt['archive']['ciphertext_sha256'], $downloadedHash)
            ) {
                throw new BackupException('Fichier téléchargé incohérent avec le reçu.');
            }

            $archivePath = $tempDirectory.DIRECTORY_SEPARATOR.'archive.zip';
            $masterKey = $this->keys->masterKey($receipt['encryption']['key_id']);
            $decryption = $this->cipher->decryptFile($encryptedPath, $archivePath, $masterKey);

            if (
                $decryption['key_id'] !== $receipt['encryption']['key_id']
                || $decryption['backup_id'] !== $backupId
                || ! hash_equals($receipt['manifest_sha256'], $decryption['manifest_sha256'])
                || $decryption['plaintext_size'] !== $receipt['encryption']['plaintext_size']
                || $decryption['block_count'] !== $receipt['encryption']['frame_count']
                || $decryption['frame_size'] !== $receipt['encryption']['frame_size']
            ) {
                throw new BackupException('En-tête chiffré incohérent avec le reçu.');
            }

            BackupFilesystem::deleteFile($encryptedPath);
            $manifest = $this->archives->verify($archivePath, $receipt['manifest_sha256']);
            $this->manifests->validate($manifest);

            if (
                $manifest['backup_id'] !== $backupId
                || $manifest['environment'] !== $environment
                || $manifest['created_at_utc'] !== $receipt['created_at_utc']
                || ! BackupArrayComparator::equals($manifest['database'], $receipt['database'])
                || count($manifest['files']) !== $receipt['files_count']
            ) {
                throw new BackupException('Manifeste incohérent avec le reçu.');
            }

            $database = $manifest['database'];
            $archive = $receipt['archive'];
            $encryption = $receipt['encryption'];

            return new AuditVerifiedBackup(
                backupId: $backupId,
                environment: $environment,
                createdAtUtc: (string) $receipt['created_at_utc'],
                completedAtUtc: (string) $receipt['completed_at_utc'],
                objectKey: (string) $archive['object_key'],
                objectVersionId: (string) $archive['s3_version_id'],
                receiptKey: (string) $entry['receipt_key'],
                receiptSha256: (string) $entry['receipt_sha256'],
                ciphertextSize: (int) $archive['ciphertext_size'],
                ciphertextSha256: (string) $archive['ciphertext_sha256'],
                manifestSha256: (string) $receipt['manifest_sha256'],
                plaintextSize: (int) $encryption['plaintext_size'],
                filesCount: (int) $receipt['files_count'],
                databaseDriver: (string) $database['driver'],
                databaseName: (string) $database['database'],
                databaseServerVersion: (string) $database['server_version'],
                manifest: $manifest,
                archivePath: $archivePath,
                workingDirectory: $tempDirectory,
            );
        } catch (Throwable $exception) {
            BackupFilesystem::deleteTree($tempDirectory);

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Vérification complète de la sauvegarde impossible.', 0, $exception);
        }
    }

    public function cleanup(AuditVerifiedBackup $backup): void
    {
        BackupFilesystem::deleteTree($backup->workingDirectory);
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
}
