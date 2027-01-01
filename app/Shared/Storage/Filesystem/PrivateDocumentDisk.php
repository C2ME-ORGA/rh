<?php

namespace App\Shared\Storage\Filesystem;

use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Exceptions\StorageUnavailableException;
use App\Shared\Storage\Support\DocumentStorageKey;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Throwable;

/**
 * Accès contrôlé au disque privé local pour les fichiers documentaires.
 *
 * Le disque public n'est jamais utilisé. Toutes les opérations vérifient
 * explicitement les retours de Laravel/Flysystem, y compris avec throw=false,
 * et traduisent les échecs en exceptions contractuelles sans exposer de
 * chemin, de clé ou d'exception brute.
 */
final class PrivateDocumentDisk
{
    private const string DISK_NAME = 'local';

    private const string WRITE_FAILED = "L'écriture du document a échoué.";

    private const string WRITE_AND_COMPENSATION_FAILED = "L'écriture du document a échoué et la suppression compensatoire du fichier a échoué.";

    private const string READ_FAILED = 'La lecture du fichier stocké a échoué.';

    private const string FILE_MISSING = 'Le fichier stocké est introuvable ou illisible.';

    public function __construct(
        private readonly FilesystemFactory $filesystems,
    ) {}

    public function assertAvailable(): void
    {
        $this->resolveDisk();
    }

    public function writeNew(string $key, string $contents): void
    {
        DocumentStorageKey::assertValid($key);
        $disk = $this->resolveDisk();

        if ($this->exists($disk, $key)) {
            throw new StorageOperationException('Un fichier de stockage existe déjà pour cette version.');
        }

        try {
            $written = $disk->put($key, $contents, ['visibility' => 'private']);
        } catch (Throwable) {
            $written = false;
        }

        if ($written !== true) {
            $this->cleanupFailedWrite($disk, $key);
        }

        if (! $this->verifyWrittenContents($disk, $key, $contents)) {
            $this->cleanupFailedWrite($disk, $key);
        }
    }

    public function read(string $key): string
    {
        DocumentStorageKey::assertValid($key);
        $disk = $this->resolveDisk();

        if (! $this->exists($disk, $key)) {
            throw new StorageOperationException(self::FILE_MISSING);
        }

        try {
            $contents = $disk->get($key);
        } catch (Throwable) {
            throw new StorageOperationException(self::READ_FAILED);
        }

        if (! is_string($contents)) {
            throw new StorageOperationException(self::READ_FAILED);
        }

        return $contents;
    }

    /**
     * Supprime uniquement un fichier non référencé dans le cadre d'une
     * compensation d'écriture. Cette méthode n'est jamais appelée par delete().
     */
    public function deleteIfPresent(string $key): void
    {
        DocumentStorageKey::assertValid($key);
        $disk = $this->resolveDisk();

        if (! $this->exists($disk, $key)) {
            return;
        }

        try {
            $deleted = $disk->delete($key);
        } catch (Throwable) {
            throw new StorageOperationException('La suppression compensatoire du fichier a échoué.');
        }

        if ($deleted !== true) {
            throw new StorageOperationException('La suppression compensatoire du fichier a échoué.');
        }

        $this->assertAbsent($disk, $key);
    }

    private function verifyWrittenContents(Filesystem $disk, string $key, string $expectedContents): bool
    {
        try {
            if (! $this->exists($disk, $key)) {
                return false;
            }

            $storedSize = $this->rawSize($disk, $key);
            $storedContents = $disk->get($key);
        } catch (Throwable) {
            return false;
        }

        if (
            ! is_int($storedSize)
            || $storedSize !== strlen($expectedContents)
            || ! is_string($storedContents)
            || strlen($storedContents) !== strlen($expectedContents)
        ) {
            return false;
        }

        return hash_equals(
            hash('sha256', $expectedContents),
            hash('sha256', $storedContents),
        );
    }

    private function cleanupFailedWrite(Filesystem $disk, string $key): never
    {
        $initial = new StorageOperationException(self::WRITE_FAILED);

        try {
            if ($this->exists($disk, $key)) {
                $deleted = $disk->delete($key);

                if ($deleted !== true) {
                    throw new StorageOperationException('La suppression compensatoire du fichier a échoué.');
                }

                $this->assertAbsent($disk, $key);
            }
        } catch (Throwable) {
            throw new StorageOperationException(
                self::WRITE_AND_COMPENSATION_FAILED,
                0,
                $initial,
            );
        }

        throw $initial;
    }

    private function assertAbsent(Filesystem $disk, string $key): void
    {
        if ($this->exists($disk, $key)) {
            throw new StorageOperationException('La suppression compensatoire du fichier a échoué.');
        }
    }

    private function rawSize(Filesystem $disk, string $key): mixed
    {
        return $disk->size($key);
    }

    private function exists(Filesystem $disk, string $key): bool
    {
        try {
            $exists = $this->rawExists($disk, $key);
        } catch (Throwable) {
            throw new StorageOperationException('La vérification du fichier stocké a échoué.');
        }

        if (! is_bool($exists)) {
            throw new StorageOperationException('La vérification du fichier stocké a échoué.');
        }

        return $exists;
    }

    private function rawExists(Filesystem $disk, string $key): mixed
    {
        return $disk->exists($key);
    }

    private function resolveDisk(): Filesystem
    {
        $configuration = config('filesystems.disks.'.self::DISK_NAME);

        if (
            ! is_array($configuration)
            || ($configuration['driver'] ?? null) !== 'local'
            || ($configuration['visibility'] ?? null) === 'public'
            || ($configuration['directory_visibility'] ?? null) === 'public'
            || ($configuration['links'] ?? null) === 'skip'
        ) {
            throw new StorageUnavailableException;
        }

        $root = $configuration['root'] ?? null;

        if (
            ! is_string($root)
            || trim($root) === ''
            || str_contains($root, "\0")
            || $this->hasAmbiguousPathSegments($root)
        ) {
            throw new StorageUnavailableException;
        }

        if (is_link($root) || (file_exists($root) && ! is_dir($root))) {
            throw new StorageUnavailableException;
        }

        if ($this->isPublicPath($root)) {
            throw new StorageUnavailableException;
        }

        try {
            return $this->filesystems->disk(self::DISK_NAME);
        } catch (Throwable) {
            throw new StorageUnavailableException;
        }
    }

    private function isPublicPath(string $root): bool
    {
        $candidates = [$this->normalizePath($root)];
        $realRoot = realpath($root);

        if ($realRoot !== false) {
            $candidates[] = $this->normalizePath($realRoot);
        }

        $publicPaths = [
            $this->normalizePath(storage_path('app/public')),
            $this->normalizePath(public_path()),
        ];

        foreach ([storage_path('app/public'), public_path()] as $publicPath) {
            $realPublicPath = realpath($publicPath);

            if ($realPublicPath !== false) {
                $publicPaths[] = $this->normalizePath($realPublicPath);
            }
        }

        foreach ($candidates as $candidate) {
            foreach (array_unique($publicPaths) as $publicPath) {
                if ($this->isSameOrInside($candidate, $publicPath)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasAmbiguousPathSegments(string $path): bool
    {
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }

    private function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $normalized = preg_replace('#/{2,}#', '/', $normalized) ?? $normalized;

        return rtrim($normalized, '/');
    }

    private function isSameOrInside(string $path, string $directory): bool
    {
        $path = strtolower($path);
        $directory = strtolower($directory);

        if ($directory === '') {
            return false;
        }

        return $path === $directory || str_starts_with($path, $directory.'/');
    }
}
