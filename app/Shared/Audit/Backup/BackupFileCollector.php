<?php

namespace App\Shared\Audit\Backup;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class BackupFileCollector
{
    /**
     * @param  list<string>  $configuredPaths
     */
    public function preflight(array $configuredPaths, string $workingDir): void
    {
        if ($configuredPaths === []) {
            throw new BackupException('Aucun chemin de fichiers métier explicitement autorisé.');
        }

        $workingDir = $this->canonicalPath($workingDir);

        foreach ($configuredPaths as $configuredPath) {
            $relativeRoot = BackupPathPolicy::normalizeConfiguredRoot($configuredPath);
            $fullPath = base_path(str_replace('/', DIRECTORY_SEPARATOR, $relativeRoot));

            if (is_link($fullPath)) {
                throw new BackupException("Lien symbolique refusé pour le chemin de sauvegarde : {$relativeRoot}.");
            }

            if (! file_exists($fullPath) || (! is_file($fullPath) && ! is_dir($fullPath))) {
                throw new BackupException("Chemin de sauvegarde introuvable : {$relativeRoot}.");
            }

            $canonicalRoot = $this->canonicalPath($fullPath);

            if ($this->isInside($canonicalRoot, $workingDir)) {
                throw new BackupException('Le répertoire de travail ne peut pas être inclus dans la sauvegarde.');
            }
        }
    }

    /**
     * @param  list<string>  $configuredPaths
     * @return list<array{relative: string, source: string, size: int, sha256: string}>
     */
    public function collect(array $configuredPaths, ?string $workingDir = null): array
    {
        $files = [];
        $workingCanonical = $workingDir === null ? null : $this->canonicalPath($workingDir);

        foreach ($configuredPaths as $configuredPath) {
            $relativeRoot = BackupPathPolicy::normalizeConfiguredRoot($configuredPath);
            $fullPath = base_path(str_replace('/', DIRECTORY_SEPARATOR, $relativeRoot));

            if (is_link($fullPath)) {
                throw new BackupException("Lien symbolique refusé pour le chemin de sauvegarde : {$relativeRoot}.");
            }

            if (! file_exists($fullPath)) {
                throw new BackupException("Chemin de sauvegarde introuvable : {$relativeRoot}.");
            }

            if (is_file($fullPath)) {
                if ($workingCanonical === null || ! $this->isInside($this->canonicalPath($fullPath), $workingCanonical)) {
                    $this->addFile($files, $relativeRoot, $fullPath);
                }

                continue;
            }

            if (! is_dir($fullPath)) {
                throw new BackupException("Chemin de sauvegarde non pris en charge : {$relativeRoot}.");
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($fullPath, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($iterator as $fileInfo) {
                if (
                    ! $fileInfo instanceof SplFileInfo
                    || $fileInfo->isLink()
                    || ! $fileInfo->isFile()
                ) {
                    continue;
                }

                $absolute = $fileInfo->getPathname();
                $canonicalAbsolute = $this->canonicalPath($absolute);

                if ($workingCanonical !== null && $this->isInside($canonicalAbsolute, $workingCanonical)) {
                    continue;
                }

                $relative = $relativeRoot.'/'.str_replace(
                    DIRECTORY_SEPARATOR,
                    '/',
                    ltrim(substr($absolute, strlen($fullPath)), '/\\'),
                );

                if (! BackupPathPolicy::isSafeRelativeFile($relative)) {
                    continue;
                }

                $this->addFile($files, $relative, $absolute);
            }
        }

        usort(
            $files,
            static fn (array $left, array $right): int => strcmp(
                strtolower((string) $left['relative']),
                strtolower((string) $right['relative']),
            ) ?: strcmp((string) $left['relative'], (string) $right['relative']),
        );

        return $files;
    }

    /**
     * @param  array<string, array{relative: string, source: string, size: int, sha256: string}>  $files
     */
    private function addFile(array &$files, string $relative, string $source): void
    {
        if (! BackupPathPolicy::isSafeRelativeFile($relative)) {
            return;
        }

        $key = strtolower($relative);

        if (isset($files[$key])) {
            throw new BackupException("Fichier de sauvegarde dupliqué : {$relative}.");
        }

        if (! is_readable($source)) {
            throw new BackupException("Lecture impossible du fichier de sauvegarde : {$relative}.");
        }

        $size = filesize($source);
        $hash = hash_file('sha256', $source);

        if ($size === false || $hash === false) {
            throw new BackupException("Lecture impossible du fichier de sauvegarde : {$relative}.");
        }

        $files[$key] = [
            'relative' => $relative,
            'source' => $source,
            'size' => $size,
            'sha256' => $hash,
        ];
    }

    private function canonicalPath(string $path): string
    {
        $resolved = realpath($path);

        if ($resolved === false) {
            throw new BackupException('Chemin de sauvegarde introuvable.');
        }

        $normalized = rtrim(str_replace('\\', '/', $resolved), '/');

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($normalized) : $normalized;
    }

    private function isInside(string $path, string $directory): bool
    {
        return $path === $directory || str_starts_with($path.'/', rtrim($directory, '/').'/');
    }
}
