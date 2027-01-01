<?php

namespace Tests\Support\Concurrency;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

final readonly class ScenarioContext
{
    private const string TEMP_DIRECTORY_NAME = 'rc246-notification-concurrency';

    private function __construct(
        public string $scenarioId,
        public string $scenarioCode,
        public string $directory,
    ) {}

    public static function create(string $scenarioCode): self
    {
        if (preg_match('/^[CDE]-[0-9]{2}$/D', $scenarioCode) !== 1) {
            throw new InvalidArgumentException('Identifiant de scénario invalide.');
        }

        $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .self::TEMP_DIRECTORY_NAME;

        if (is_link($root)) {
            throw new RuntimeException('Le répertoire temporaire de concurrence ne peut pas être un lien symbolique.');
        }

        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Impossible de créer le répertoire temporaire de concurrence.');
        }

        $root = realpath($root);

        if (! is_string($root)) {
            throw new RuntimeException('Le répertoire temporaire de concurrence est introuvable.');
        }

        $directory = $root.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16));

        if (! @mkdir($directory, 0700)) {
            throw new RuntimeException('Impossible de créer le répertoire isolé du scénario.');
        }

        @chmod($directory, 0700);

        return new self(
            scenarioId: self::uuid(),
            scenarioCode: $scenarioCode,
            directory: $directory,
        );
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function writeWorkerSpec(
        string $workerId,
        string $operation,
        string $bootGate,
        array $parameters,
        ConcurrencyProfile $profile,
    ): string {
        self::assertToken($workerId, 'Identifiant de worker');
        self::assertToken($bootGate, 'Identifiant de barrière');

        $spec = [
            'scenario_id' => $this->scenarioId,
            'scenario_code' => $this->scenarioCode,
            'worker_id' => $workerId,
            'operation' => $operation,
            'boot_gate' => $bootGate,
            'directory' => $this->directory,
            'timeout_seconds' => $profile->processTimeoutSeconds,
            'stale_after_seconds' => 1,
            'parameters' => $parameters,
        ];

        try {
            $contents = json_encode(
                $spec,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (Throwable $exception) {
            throw new RuntimeException('Impossible de sérialiser le contexte de worker.', 0, $exception);
        }

        if (strlen($contents) > 65536) {
            throw new RuntimeException('Le contexte de worker dépasse la taille autorisée.');
        }

        $path = $this->directory.DIRECTORY_SEPARATOR.'worker-'.$workerId.'.json';
        $handle = @fopen($path, 'xb');

        if (! is_resource($handle)) {
            throw new RuntimeException('Impossible de créer le fichier privé du worker.');
        }

        try {
            @chmod($path, 0600);

            if (fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle)) {
                throw new RuntimeException('Écriture incomplète du contexte de worker.');
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    public function cleanup(): void
    {
        $root = realpath(sys_get_temp_dir().DIRECTORY_SEPARATOR.self::TEMP_DIRECTORY_NAME);
        $directory = realpath($this->directory);

        if (
            ! is_string($root)
            || ! is_string($directory)
            || ! str_starts_with(
                strtolower($directory),
                strtolower($root.DIRECTORY_SEPARATOR),
            )
        ) {
            return;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $directory,
                    FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO,
                ),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $entry) {
                if (! $entry instanceof SplFileInfo) {
                    continue;
                }

                $path = $entry->getPathname();

                if ($entry->isLink() || ! $entry->isDir()) {
                    @unlink($path);

                    continue;
                }

                @rmdir($path);
            }
        } catch (Throwable) {
            // Le répertoire parent est toujours une création aléatoire réservée à ce scénario.
        }

        @rmdir($directory);
    }

    private static function assertToken(string $value, string $label): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$label} invalide.");
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'
            .substr($hex, 16, 4).'-'.substr($hex, 20);
    }
}
