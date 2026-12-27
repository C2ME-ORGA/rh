<?php

namespace App\Shared\Audit\Backup;

final class BackupRestoreTargetGuard
{
    public function resolveFilesDirectory(?string $explicitDirectory, string $backupId, string $workingRoot): string
    {
        $backupId = (new BackupObjectLayout)->assertBackupId($backupId);

        if ($explicitDirectory !== null) {
            $candidate = trim($explicitDirectory);

            if ($candidate === '') {
                throw new BackupException('Répertoire de fichiers de restauration invalide.');
            }
        } else {
            $configured = config('audit.backup.restore_files_dir');

            if (! is_string($configured) || trim($configured) === '') {
                throw new BackupException('Répertoire de fichiers de restauration non configuré.');
            }

            $candidate = rtrim(trim($configured), '/\\')
                .DIRECTORY_SEPARATOR.$backupId
                .DIRECTORY_SEPARATOR.'files';
        }

        $canonical = $this->canonicalizeDestination($candidate);
        $this->assertNotOverlappingLivePaths($canonical, $workingRoot);

        if (file_exists($canonical)) {
            if (! is_dir($canonical)) {
                throw new BackupException('Le répertoire de fichiers de restauration n’est pas un répertoire.');
            }

            $entries = scandir($canonical);

            if ($entries === false || count($entries) > 2) {
                throw new BackupException('Restauration refusée : le répertoire de fichiers cible n’est pas vide.');
            }
        }

        return $canonical;
    }

    private function canonicalizeDestination(string $path): string
    {
        $path = trim($path);

        if (
            $path === ''
            || str_contains($path, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            throw new BackupException('Chemin de restauration invalide ou ambigu.');
        }

        $slashPath = str_replace('\\', '/', $path);

        if (str_starts_with($slashPath, '//')) {
            throw new BackupException('Chemin réseau UNC refusé pour la restauration.');
        }

        if (str_contains($slashPath, '//')) {
            throw new BackupException('Chemin de restauration ambigu : séparateurs répétés.');
        }

        $isWindowsDrive = preg_match('/^([A-Za-z]:)\//', $slashPath, $matches) === 1;

        if ($isWindowsDrive) {
            $root = $matches[1];
            $relative = substr($slashPath, strlen($root) + 1);
            $filesystemRoot = $root.DIRECTORY_SEPARATOR;
        } elseif (str_starts_with($slashPath, '/')) {
            $root = '';
            $relative = ltrim($slashPath, '/');
            $filesystemRoot = DIRECTORY_SEPARATOR;
        } else {
            throw new BackupException('Le répertoire de fichiers de restauration doit être un chemin absolu.');
        }

        $relative = rtrim($relative, '/');

        if ($relative === '') {
            throw new BackupException('Chemin absolu de restauration invalide.');
        }

        $segments = explode('/', $relative);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new BackupException('Chemin absolu de restauration invalide.');
            }

            if (str_contains($segment, ':')) {
                throw new BackupException('Chemin de restauration ambigu.');
            }
        }

        $current = $filesystemRoot;
        $count = count($segments);

        foreach ($segments as $index => $segment) {
            $next = rtrim($current, '/\\').DIRECTORY_SEPARATOR.$segment;

            if (is_link($next)) {
                throw new BackupException('Composant symbolique refusé dans le chemin de restauration.');
            }

            if (file_exists($next)) {
                if (! is_dir($next)) {
                    if ($index === $count - 1) {
                        throw new BackupException('Le répertoire de fichiers de restauration n’est pas un répertoire.');
                    }

                    throw new BackupException('Composant non répertoire dans le chemin de restauration.');
                }

                $real = realpath($next);

                if ($real === false) {
                    throw new BackupException('Canonicalisation du chemin de restauration impossible.');
                }

                if ($this->pathKey($this->normalizeForComparison($real)) !== $this->pathKey($this->normalizeForComparison($next))) {
                    throw new BackupException('Chemin de restauration ambigu ou symbolique.');
                }

                $current = $real;

                continue;
            }

            if (! is_dir($current) || ! is_writable($current)) {
                throw new BackupException('Le parent existant du répertoire de restauration est invalide ou non inscriptible.');
            }

            $canonical = $current;

            foreach (array_slice($segments, $index) as $remainingSegment) {
                $canonical = rtrim($canonical, '/\\').DIRECTORY_SEPARATOR.$remainingSegment;
            }

            return $canonical;
        }

        if (! is_dir($current)) {
            throw new BackupException('Le répertoire de fichiers de restauration n’est pas un répertoire.');
        }

        return $current;
    }

    private function assertNotOverlappingLivePaths(string $candidate, string $workingRoot): void
    {
        $candidateKey = $this->pathKey($this->normalizeForComparison($candidate));
        $base = $this->applicationBasePath();
        $baseKey = $this->pathKey($this->normalizeForComparison($base));

        if ($candidateKey === $baseKey) {
            throw new BackupException('Restauration refusée : la racine applicative ne peut pas être une cible.');
        }

        if (str_starts_with($candidateKey, $baseKey.'/')) {
            $relative = substr($candidateKey, strlen($baseKey) + 1);

            if (
                ! str_starts_with($relative, 'storage/app/private/')
                || str_starts_with($relative, 'storage/app/private/backup-work/')
                || $relative === 'storage/app/private/backup-work'
            ) {
                throw new BackupException('Restauration refusée : la cible doit être isolée du code et des données applicatives.');
            }
        }

        $working = $this->canonicalizeExistingOrNormalized($workingRoot);
        $this->assertDisjoint($candidateKey, $this->pathKey($this->normalizeForComparison($working)), 'du répertoire de travail de sauvegarde');

        $configuredPaths = config('audit.backup.include_paths');

        if (is_array($configuredPaths)) {
            foreach ($configuredPaths as $configuredPath) {
                if (! is_string($configuredPath) || trim($configuredPath) === '') {
                    continue;
                }

                try {
                    $relativeRoot = BackupPathPolicy::normalizeConfiguredRoot($configuredPath);
                } catch (BackupException) {
                    continue;
                }

                $liveRoot = $this->canonicalizeExistingOrNormalized(base_path($relativeRoot));
                $this->assertDisjoint($candidateKey, $this->pathKey($this->normalizeForComparison($liveRoot)), 'd’un chemin de fichiers métier');
            }
        }
    }

    private function applicationBasePath(): string
    {
        $real = realpath(base_path());

        if ($real === false) {
            throw new BackupException('Chemin racine applicatif impossible à canonicaliser.');
        }

        return $real;
    }

    private function canonicalizeExistingOrNormalized(string $path): string
    {
        $real = realpath($path);

        if ($real !== false) {
            return $real;
        }

        return $this->normalizeForComparison($path);
    }

    private function assertDisjoint(string $candidateKey, string $otherKey, string $label): void
    {
        if (
            $candidateKey === $otherKey
            || str_starts_with($candidateKey, $otherKey.'/')
            || str_starts_with($otherKey, $candidateKey.'/')
        ) {
            throw new BackupException("Restauration refusée : la cible chevauche {$label}.");
        }
    }

    private function normalizeForComparison(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $normalized = preg_replace('#/{2,}#', '/', $normalized) ?? $normalized;

        return rtrim($normalized, '/');
    }

    private function pathKey(string $path): string
    {
        return strtolower($path);
    }
}
