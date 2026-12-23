<?php

namespace App\Shared\Audit\Backup;

use Carbon\CarbonImmutable;

final class BackupObjectLayout
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    private const string ENVIRONMENT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    private const string TIMESTAMP_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    public function environment(): string
    {
        $environment = config('app.env');

        if (! is_string($environment) || preg_match(self::ENVIRONMENT_PATTERN, $environment) !== 1) {
            throw new BackupException('Environnement applicatif invalide pour la sauvegarde.');
        }

        return $environment;
    }

    public static function isValidBackupId(string $backupId): bool
    {
        return preg_match(self::UUID_PATTERN, $backupId) === 1;
    }

    public function assertBackupId(string $backupId): string
    {
        $normalized = strtolower(trim($backupId));

        if (preg_match(self::UUID_PATTERN, $normalized) !== 1) {
            throw new BackupException('Identifiant de sauvegarde invalide.');
        }

        return $normalized;
    }

    public function objectKey(string $backupId, string $createdAtUtc): string
    {
        $backupId = $this->assertBackupId($backupId);
        $createdAt = self::parseTimestamp($createdAtUtc);

        return sprintf(
            'backups/%s/%s/%s/%s/archive.c2me',
            $this->environment(),
            $createdAt->format('Y'),
            $createdAt->format('m'),
            $backupId,
        );
    }

    public function receiptKey(string $backupId, string $createdAtUtc): string
    {
        $backupId = $this->assertBackupId($backupId);
        $createdAt = self::parseTimestamp($createdAtUtc);

        return sprintf(
            'backups/%s/%s/%s/%s/receipt.json',
            $this->environment(),
            $createdAt->format('Y'),
            $createdAt->format('m'),
            $backupId,
        );
    }

    public function indexKey(): string
    {
        return sprintf('indexes/%s/backups.json', $this->environment());
    }

    public static function parseTimestamp(string $value): CarbonImmutable
    {
        if (preg_match(self::TIMESTAMP_PATTERN, $value) !== 1) {
            throw new BackupException('Horodatage UTC invalide.');
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, 'UTC');

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new BackupException('Horodatage UTC invalide.');
        }

        return $parsed;
    }

    public static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
