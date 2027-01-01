<?php

namespace Tests\Support\Process;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class ProtectedProcessInput
{
    private const string TEMP_ROOT = 'rc246-protected-process-input';

    private const int MAX_PAYLOAD_BYTES = 65536;

    private const int ORPHAN_GRACE_SECONDS = 900;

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
            self::cleanupOrphansIn($root);
            $pid = getmypid();

            if (! is_int($pid) || $pid < 1) {
                throw new RuntimeException('Identifiant de processus local indisponible.');
            }

            $directory = $root.DIRECTORY_SEPARATOR.$pid.'-'.bin2hex(random_bytes(16));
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

            if (DIRECTORY_SEPARATOR === '\\') {
                WindowsFileAcl::restrict($directory, true);
            } else {
                @chmod($directory, 0700);
            }

            $handle = @fopen($path, 'xb');

            if (! is_resource($handle)) {
                throw new RuntimeException('Fichier temporaire protégé impossible à créer.');
            }

            try {
                if (DIRECTORY_SEPARATOR === '\\') {
                    WindowsFileAcl::restrict($path, false);
                    self::assertSafeLocation($directory, $path);
                } else {
                    @chmod($path, 0600);
                    self::assertProtectedPermissions($directory, $path);
                }

                if (fwrite($handle, $encoded) !== strlen($encoded) || ! fflush($handle)) {
                    throw new RuntimeException('Écriture du fichier temporaire protégé incomplète.');
                }
            } finally {
                fclose($handle);
            }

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

        if (DIRECTORY_SEPARATOR === '\\') {
            WindowsFileAcl::assertRestricted($directory, true);
            WindowsFileAcl::assertRestricted($resolved, false);
        } else {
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

    public static function cleanupOrphans(): int
    {
        $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .self::TEMP_ROOT;

        if (is_link($root) || ! is_dir($root)) {
            return 0;
        }

        $resolved = realpath($root);

        if (! is_string($resolved)) {
            return 0;
        }

        return self::cleanupOrphansIn($resolved);
    }

    private static function cleanupOrphansIn(string $root): int
    {
        $entries = @scandir($root);

        if (! is_array($entries)) {
            return 0;
        }

        $cleaned = 0;

        foreach ($entries as $entry) {
            if (preg_match('/^([1-9][0-9]*)-[0-9a-f]{32}$/D', $entry, $matches) !== 1) {
                continue;
            }

            $pid = (int) $matches[1];

            if ($pid === getmypid() || self::processIsAlive($pid)) {
                continue;
            }

            $directory = $root.DIRECTORY_SEPARATOR.$entry;

            if (is_link($directory)) {
                continue;
            }

            $resolvedDirectory = realpath($directory);

            if (
                ! is_string($resolvedDirectory)
                || ! is_dir($resolvedDirectory)
                || ! str_starts_with(
                    strtolower($resolvedDirectory),
                    strtolower($root.DIRECTORY_SEPARATOR),
                )
            ) {
                continue;
            }

            $payload = $resolvedDirectory.DIRECTORY_SEPARATOR.'payload.json';
            $directoryMtime = @filemtime($resolvedDirectory);
            $payloadMtime = is_file($payload) && ! is_link($payload) ? @filemtime($payload) : false;

            if (! is_int($directoryMtime) || ! is_int($payloadMtime)) {
                continue;
            }

            if (max($directoryMtime, $payloadMtime) > time() - self::ORPHAN_GRACE_SECONDS) {
                continue;
            }

            if (is_file($payload) && ! is_link($payload)) {
                @unlink($payload);
            }

            if (@rmdir($resolvedDirectory)) {
                $cleaned++;
            }
        }

        return $cleaned;
    }

    private static function processIsAlive(int $pid): bool
    {
        if ($pid === getmypid()) {
            return true;
        }

        if (function_exists('posix_kill')) {
            if (@posix_kill($pid, 0)) {
                return true;
            }

            return function_exists('posix_get_last_error') && posix_get_last_error() === 1;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            try {
                $process = new Process(
                    ['tasklist.exe', '/FI', 'PID eq '.$pid, '/NH', '/FO', 'CSV'],
                    null,
                    null,
                    null,
                    10,
                );
                $process->run();

                if (! $process->isSuccessful()) {
                    return true;
                }

                return preg_match(
                    '/^"[^"]*","'.preg_quote((string) $pid, '/').'"/m',
                    trim($process->getOutput()),
                ) === 1;
            } catch (Throwable) {
                return true;
            }
        }

        if (is_dir('/proc')) {
            return is_dir('/proc/'.$pid);
        }

        return true;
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

        if (DIRECTORY_SEPARATOR === '\\') {
            WindowsFileAcl::restrict($root, true);
        } else {
            @chmod($root, 0700);
        }

        $resolved = realpath($root);

        if (! is_string($resolved)) {
            throw new RuntimeException('Répertoire temporaire protégé introuvable.');
        }

        return $resolved;
    }

    private static function assertProtectedPermissions(string $directory, string $path): void
    {
        self::assertSafeLocation($directory, $path);

        $resolvedDirectory = realpath($directory);
        $resolvedPath = realpath($path);

        if (! is_string($resolvedDirectory) || ! is_string($resolvedPath)) {
            throw new RuntimeException('Canal temporaire protégé incohérent.');
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            WindowsFileAcl::assertRestricted($resolvedDirectory, true);
            WindowsFileAcl::assertRestricted($resolvedPath, false);

            return;
        }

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

    private static function assertSafeLocation(string $directory, string $path): void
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
    }
}
