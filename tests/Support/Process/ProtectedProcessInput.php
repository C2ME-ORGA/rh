<?php

namespace Tests\Support\Process;

use JsonException;
use RuntimeException;
use Throwable;

final class ProtectedProcessInput
{
    private const string TEMP_ROOT = 'rc246-protected-process-input';

    private const int MAX_PAYLOAD_BYTES = 65536;

    private ?string $path;

    private ?string $directory;

    private function __construct(string $directory, string $path)
    {
        $this->directory = $directory;
        $this->path = $path;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function create(array $payload): self
    {
        $directory = null;
        $path = null;

        try {
            $root = self::rootDirectory();
            $directory = $root.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16));
            $path = $directory.DIRECTORY_SEPARATOR.'payload.json';

            $encoded = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );

            if (! is_string($encoded) || $encoded === '' || strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
                throw new RuntimeException('Charge utile trop grande ou invalide.');
            }

            if (! @mkdir($directory, 0700)) {
                throw new RuntimeException('Répertoire temporaire protégé impossible à créer.');
            }

            @chmod($directory, 0700);

            $handle = @fopen($path, 'xb');

            if (! is_resource($handle)) {
                throw new RuntimeException('Fichier temporaire protégé impossible à créer.');
            }

            try {
                if (fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle)) {
                    throw new RuntimeException('Écriture du fichier temporaire protégé incomplète.');
                }
            } finally {
                fclose($handle);
            }

            @chmod($path, 0600);
            self::assertProtectedPermissions($directory, $path);

            $instance = new self($directory, $path);

            register_shutdown_function(static function () use ($instance): void {
                $instance->cleanup();
            });

            return $instance;
        } catch (Throwable) {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }

            if (is_string($directory) && is_dir($directory)) {
                @rmdir($directory);
            }

            throw new RuntimeException('Création du canal temporaire protégé impossible.');
        }
    }

    public function path(): string
    {
        if ($this->path === null) {
            throw new RuntimeException('Canal temporaire protégé déjà nettoyé.');
        }

        return $this->path;
    }

    public function directory(): string
    {
        if ($this->directory === null) {
            throw new RuntimeException('Canal temporaire protégé déjà nettoyé.');
        }

        return $this->directory;
    }

    /**
     * @return array<string, mixed>
     */
    public static function readAndConsume(string $path): array
    {
        $root = realpath(rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.self::TEMP_ROOT);
        $resolved = realpath($path);

        if (
            ! is_string($root)
            || ! is_string($resolved)
            || is_link($path)
            || ! str_starts_with(strtolower($resolved), strtolower($root.DIRECTORY_SEPARATOR))
        ) {
            throw new RuntimeException('Canal temporaire protégé hors du répertoire autorisé.');
        }

        $directory = dirname($resolved);
        $size = filesize($resolved);

        if (! is_int($size) || $size < 1 || $size > self::MAX_PAYLOAD_BYTES) {
            throw new RuntimeException('Taille du canal temporaire protégé invalide.');
        }

        if (DIRECTORY_SEPARATOR !== '\\') {
            $filePermissions = @fileperms($resolved);
            $directoryPermissions = @fileperms($directory);

            if (
                $filePermissions === false
                || ($filePermissions & 0077) !== 0
                || $directoryPermissions === false
                || ($directoryPermissions & 0077) !== 0
            ) {
                throw new RuntimeException('Permissions du canal temporaire protégé insuffisantes.');
            }
        }

        $contents = file_get_contents($resolved);

        if (! is_string($contents)) {
            throw new RuntimeException('Lecture du canal temporaire protégé impossible.');
        }

        try {
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            @unlink($resolved);
            @rmdir($directory);

            throw new RuntimeException('Contenu du canal temporaire protégé invalide.');
        }

        @unlink($resolved);
        @rmdir($directory);

        if (! is_array($payload)) {
            throw new RuntimeException('Contenu du canal temporaire protégé invalide.');
        }

        return $payload;
    }

    public function cleanup(): void
    {
        $path = $this->path;
        $directory = $this->directory;
        $this->path = null;
        $this->directory = null;

        if (is_string($path) && (is_file($path) || is_link($path))) {
            @unlink($path);
        }

        if (is_string($directory) && is_dir($directory)) {
            @rmdir($directory);
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    private static function rootDirectory(): string
    {
        $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .self::TEMP_ROOT;

        if (is_link($root)) {
            throw new RuntimeException('Répertoire temporaire protégé invalide.');
        }

        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Répertoire temporaire protégé impossible à créer.');
        }

        @chmod($root, 0700);
        $resolved = realpath($root);

        if (! is_string($resolved)) {
            throw new RuntimeException('Répertoire temporaire protégé introuvable.');
        }

        return $resolved;
    }

    private static function assertProtectedPermissions(string $directory, string $path): void
    {
        $resolvedDirectory = realpath($directory);
        $resolvedPath = realpath($path);
        $projectRoot = realpath(dirname(__DIR__, 3));

        if (
            ! is_string($resolvedDirectory)
            || ! is_string($resolvedPath)
            || dirname($resolvedPath) !== $resolvedDirectory
            || is_link($path)
        ) {
            throw new RuntimeException('Canal temporaire protégé incohérent.');
        }

        if (
            is_string($projectRoot)
            && str_starts_with(
                strtolower($resolvedPath),
                strtolower($projectRoot.DIRECTORY_SEPARATOR),
            )
        ) {
            throw new RuntimeException('Canal temporaire protégé dans un emplacement interdit.');
        }

        if (DIRECTORY_SEPARATOR !== '\\') {
            $filePermissions = @fileperms($resolvedPath);
            $directoryPermissions = @fileperms($resolvedDirectory);

            if (
                $filePermissions === false
                || ($filePermissions & 0777) !== 0600
                || $directoryPermissions === false
                || ($directoryPermissions & 0777) !== 0700
            ) {
                throw new RuntimeException('Permissions du canal temporaire protégé insuffisantes.');
            }
        }
    }
}
