<?php

namespace App\Shared\Audit\Backup;

final class BackupPathPolicy
{
    /**
     * @var list<string>
     */
    private const array DENIED_SEGMENTS = [
        '.git',
        'vendor',
        'node_modules',
        'cache',
        'caches',
        'logs',
        'sessions',
        'tmp',
        'temp',
    ];

    /**
     * @var list<string>
     */
    private const array DENIED_FILES = [
        '.npmrc',
        '.phpunit.result.cache',
        'auth.json',
        'id_rsa',
        'id_ed25519',
    ];

    public static function normalizeConfiguredRoot(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));

        if (
            $path === ''
            || str_contains($path, "\0")
            || str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:\//', $path) === 1
        ) {
            throw new BackupException('Chemin de sauvegarde configuré invalide.');
        }

        $path = preg_replace('#/{2,}#', '/', $path) ?? $path;

        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        $path = rtrim($path, '/');
        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new BackupException('Chemin de sauvegarde configuré invalide.');
            }
        }

        if (strtolower($segments[0]) === 'storage' && count($segments) === 1) {
            throw new BackupException('Le répertoire storage complet ne peut pas être sauvegardé.');
        }

        if (self::isDeniedRelative($path)) {
            throw new BackupException("Chemin de sauvegarde interdit : {$path}.");
        }

        return $path;
    }

    public static function isSafeRelativeFile(string $path): bool
    {
        if (
            $path === ''
            || str_starts_with($path, '/')
            || str_contains($path, '\\')
            || str_contains($path, "\0")
            || preg_match('/^[A-Za-z]:/', $path) === 1
        ) {
            return false;
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return ! self::isDeniedRelative($path);
    }

    public static function isDeniedRelative(string $relativePath): bool
    {
        $relativePath = str_replace('\\', '/', $relativePath);

        if (
            $relativePath === ''
            || str_starts_with($relativePath, '/')
            || str_contains($relativePath, "\0")
        ) {
            return true;
        }

        $segments = explode('/', $relativePath);
        $lowerSegments = array_map('strtolower', $segments);

        if ($lowerSegments[0] === 'storage' && count($lowerSegments) === 1) {
            return true;
        }

        foreach ($lowerSegments as $segment) {
            if (in_array($segment, self::DENIED_SEGMENTS, true)) {
                return true;
            }
        }

        $baseName = strtolower((string) end($lowerSegments));

        if (
            $baseName === '.env'
            || str_starts_with($baseName, '.env.')
            || in_array($baseName, self::DENIED_FILES, true)
            || preg_match('/\.(?:pem|key|p12|pfx|sqlite|sqlite-journal)$/i', $baseName) === 1
        ) {
            return true;
        }

        $normalized = strtolower($relativePath);

        return str_starts_with($normalized, 'storage/framework/')
            || str_starts_with($normalized, 'storage/logs/')
            || str_starts_with($normalized, 'bootstrap/cache/')
            || str_contains($normalized, '/storage/framework/')
            || str_contains($normalized, '/storage/logs/')
            || str_contains($normalized, '/bootstrap/cache/');
    }
}
