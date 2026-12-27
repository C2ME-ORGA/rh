<?php

namespace App\Shared\Audit\Backup;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class BackupFilesystem
{
    public static function ensurePrivateDirectory(string $path): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new BackupException('Répertoire de travail invalide.');
        }

        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new BackupException('Création du répertoire de travail impossible.');
        }

        if (is_link($path)) {
            throw new BackupException('Le répertoire de travail ne doit pas être un lien symbolique.');
        }

        @chmod($path, 0700);
    }

    public static function assertFreeSpace(string $directory, int $minimumBytes): void
    {
        if ($minimumBytes < 0) {
            throw new BackupException('Seuil minimal d’espace disque invalide.');
        }

        $available = @disk_free_space($directory);

        if ($available === false) {
            throw new BackupException('Espace disque disponible illisible.');
        }

        if ($available < $minimumBytes) {
            throw new BackupException('Espace disque insuffisant pour la sauvegarde.');
        }
    }

    public static function deleteFile(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            if (! @unlink($path) && (is_file($path) || is_link($path))) {
                throw new BackupException('Suppression d’un fichier temporaire impossible.');
            }
        }
    }

    public static function deleteTree(string $path): void
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');

        if ($normalized === '' || $normalized === '/' || preg_match('/^[A-Za-z]:$/', $normalized) === 1) {
            throw new BackupException('Racine de suppression temporaire interdite.');
        }

        if (is_link($path)) {
            self::deleteFile($path);

            return;
        }

        if (! file_exists($path)) {
            return;
        }

        if (is_file($path)) {
            self::deleteFile($path);

            return;
        }

        if (! is_dir($path)) {
            throw new BackupException('Élément temporaire non supprimable.');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }

            $itemPath = $item->getPathname();

            if ($item->isLink() || $item->isFile()) {
                self::deleteFile($itemPath);
            } elseif ($item->isDir()) {
                if (! @rmdir($itemPath) && is_dir($itemPath)) {
                    throw new BackupException('Suppression d’un répertoire temporaire impossible.');
                }
            }
        }

        if (! @rmdir($path) && is_dir($path)) {
            throw new BackupException('Suppression du répertoire temporaire impossible.');
        }
    }

    /**
     * Nettoie le contenu du répertoire de travail d'une sauvegarde sans
     * supprimer l'état JSON conservé pour le diagnostic.
     */
    public static function cleanBackupDirectory(string $directory, string $keptFileName = 'state.json'): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);

        if ($entries === false) {
            throw new BackupException('Lecture du répertoire de travail impossible.');
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === $keptFileName) {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (is_dir($path) && ! is_link($path)) {
                self::deleteTree($path);
            } else {
                self::deleteFile($path);
            }
        }
    }

    public static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
