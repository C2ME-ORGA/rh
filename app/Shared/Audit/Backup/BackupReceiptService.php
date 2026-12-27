<?php

namespace App\Shared\Audit\Backup;

final class BackupReceiptService
{
    public const string SCHEMA = 'c2me-audit-backup-receipt/v1';

    public function __construct(
        private readonly BackupSignedDocument $documents,
        private readonly BackupObjectLayout $layout,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function encode(array $payload): string
    {
        $this->validate($payload);

        return $this->documents->encode($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function decode(string $raw): array
    {
        $payload = $this->documents->decode($raw);
        $this->validate($payload);

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function validate(array $payload): void
    {
        $required = [
            'schema',
            'backup_id',
            'environment',
            'created_at_utc',
            'completed_at_utc',
            'manifest_sha256',
            'archive',
            'encryption',
            'database',
            'files_count',
        ];

        foreach ($required as $key) {
            if (! array_key_exists($key, $payload)) {
                throw new BackupException('Reçu de sauvegarde incomplet.');
            }
        }

        if (
            $payload['schema'] !== self::SCHEMA
            || $payload['environment'] !== $this->layout->environment()
            || ! is_string($payload['backup_id'] ?? null)
            || ! BackupObjectLayout::isValidBackupId($payload['backup_id'])
            || ! is_string($payload['created_at_utc'] ?? null)
            || ! is_string($payload['completed_at_utc'] ?? null)
            || ! is_string($payload['manifest_sha256'] ?? null)
            || ! BackupManifestService::isSha256($payload['manifest_sha256'])
            || ! is_int($payload['files_count'] ?? null)
            || $payload['files_count'] < 0
        ) {
            throw new BackupException('Reçu de sauvegarde invalide.');
        }

        $backupId = strtolower($payload['backup_id']);
        $createdAt = BackupObjectLayout::parseTimestamp($payload['created_at_utc']);
        $completedAt = BackupObjectLayout::parseTimestamp($payload['completed_at_utc']);

        if ($completedAt->lessThan($createdAt)) {
            throw new BackupException('Dates du reçu de sauvegarde incohérentes.');
        }

        $archive = $payload['archive'] ?? null;

        if (
            ! is_array($archive)
            || ! is_string($archive['object_key'] ?? null)
            || $archive['object_key'] !== $this->layout->objectKey($backupId, $payload['created_at_utc'])
            || ! is_int($archive['ciphertext_size'] ?? null)
            || $archive['ciphertext_size'] < 1
            || ! is_string($archive['ciphertext_sha256'] ?? null)
            || ! BackupManifestService::isSha256($archive['ciphertext_sha256'])
            || ! is_string($archive['s3_version_id'] ?? null)
            || trim($archive['s3_version_id']) === ''
            || strlen($archive['s3_version_id']) > 1024
        ) {
            throw new BackupException('Description d’archive invalide dans le reçu.');
        }

        $encryption = $payload['encryption'] ?? null;

        if (
            ! is_array($encryption)
            || ($encryption['format'] ?? null) !== BackupCipher::MAGIC
            || ($encryption['version'] ?? null) !== BackupCipher::FORMAT_VERSION
            || ($encryption['cipher'] ?? null) !== 'AES-256-GCM'
            || ($encryption['kdf'] ?? null) !== 'HKDF-SHA256'
            || ! is_string($encryption['key_id'] ?? null)
            || trim($encryption['key_id']) === ''
            || strlen($encryption['key_id']) > 128
            || ! is_int($encryption['frame_size'] ?? null)
            || $encryption['frame_size'] < 1
            || $encryption['frame_size'] > BackupCipher::MAX_FRAME_SIZE
            || ! is_int($encryption['frame_count'] ?? null)
            || $encryption['frame_count'] < 0
            || $encryption['frame_count'] > BackupCipher::MAX_BLOCKS
            || ! is_int($encryption['plaintext_size'] ?? null)
            || $encryption['plaintext_size'] < 0
            || $encryption['plaintext_size'] > BackupCipher::MAX_PLAINTEXT_BYTES
        ) {
            throw new BackupException('Description de chiffrement invalide dans le reçu.');
        }

        $database = $payload['database'] ?? null;

        if (
            ! is_array($database)
            || ! in_array($database['driver'] ?? null, ['mysql', 'mariadb'], true)
            || ! is_string($database['server_version'] ?? null)
            || trim($database['server_version']) === ''
            || strlen($database['server_version']) > 255
            || ! is_string($database['database'] ?? null)
            || trim($database['database']) === ''
            || strlen($database['database']) > 255
            || ($database['entry'] ?? null) !== 'database/dump.sql'
            || ! is_int($database['size'] ?? null)
            || $database['size'] < 1
            || ! is_string($database['sha256'] ?? null)
            || ! BackupManifestService::isSha256($database['sha256'])
            || ($database['includes_activity_log'] ?? null) !== true
        ) {
            throw new BackupException('Description de base de données invalide dans le reçu.');
        }
    }

    public static function digest(string $raw): string
    {
        return hash('sha256', $raw);
    }
}
