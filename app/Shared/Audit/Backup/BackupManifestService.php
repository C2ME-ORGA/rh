<?php

namespace App\Shared\Audit\Backup;

final class BackupManifestService
{
    public const string SCHEMA = 'c2me-audit-backup-manifest/v1';

    /**
     * @param  array{driver: string, server_version: string, database: string, dump_size: int, dump_sha256: string}  $database
     * @param  list<array{relative: string, source: string, size: int, sha256: string}>  $files
     */
    public function build(
        string $backupId,
        string $environment,
        string $createdAtUtc,
        array $database,
        array $files,
    ): string {
        $manifestFiles = [];

        foreach ($files as $file) {
            $manifestFiles[] = [
                'path' => $file['relative'],
                'size' => $file['size'],
                'sha256' => $file['sha256'],
            ];
        }

        usort(
            $manifestFiles,
            static fn (array $left, array $right): int => strcmp(
                strtolower((string) $left['path']),
                strtolower((string) $right['path']),
            ) ?: strcmp((string) $left['path'], (string) $right['path']),
        );

        $manifest = [
            'schema' => self::SCHEMA,
            'backup_id' => strtolower($backupId),
            'environment' => $environment,
            'created_at_utc' => $createdAtUtc,
            'database' => [
                'driver' => $database['driver'],
                'server_version' => $database['server_version'],
                'database' => $database['database'],
                'entry' => 'database/dump.sql',
                'size' => $database['dump_size'],
                'sha256' => strtolower($database['dump_sha256']),
                'includes_activity_log' => true,
            ],
            'files' => $manifestFiles,
        ];

        $this->validate($manifest);

        try {
            return json_encode(
                $manifest,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (\JsonException) {
            throw new BackupException('Sérialisation du manifeste impossible.');
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function validate(array $manifest): void
    {
        if (
            ($manifest['schema'] ?? null) !== self::SCHEMA
            || ! is_string($manifest['backup_id'] ?? null)
            || ! BackupObjectLayout::isValidBackupId($manifest['backup_id'])
            || ! is_string($manifest['environment'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $manifest['environment']) !== 1
            || ! is_string($manifest['created_at_utc'] ?? null)
        ) {
            throw new BackupException('Manifeste de sauvegarde invalide.');
        }

        BackupObjectLayout::parseTimestamp($manifest['created_at_utc']);

        $database = $manifest['database'] ?? null;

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
            || ! self::isSha256($database['sha256'])
            || ($database['includes_activity_log'] ?? null) !== true
        ) {
            throw new BackupException('Description de base de données invalide dans le manifeste.');
        }

        $files = $manifest['files'] ?? null;

        if (! is_array($files) || ! array_is_list($files) || count($files) > 100_000) {
            throw new BackupException('Liste de fichiers invalide dans le manifeste.');
        }

        $previousPath = null;

        foreach ($files as $file) {
            if (
                ! is_array($file)
                || ! is_string($file['path'] ?? null)
                || ! BackupPathPolicy::isSafeRelativeFile($file['path'])
                || ! is_int($file['size'] ?? null)
                || $file['size'] < 0
                || ! is_string($file['sha256'] ?? null)
                || ! self::isSha256($file['sha256'])
            ) {
                throw new BackupException('Entrée de fichiers invalide dans le manifeste.');
            }

            $path = strtolower($file['path']);

            if ($previousPath !== null && strcmp($previousPath, $path) >= 0) {
                throw new BackupException('Fichiers du manifeste non triés ou dupliqués.');
            }

            $previousPath = $path;
        }
    }

    public static function isSha256(string $value): bool
    {
        return strlen($value) === 64 && ctype_xdigit($value);
    }
}
