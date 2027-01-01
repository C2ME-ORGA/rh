<?php

namespace Tests\Support\Infrastructure;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class ProgrammableSmtpServer
{
    private readonly string $directory;

    private readonly string $specPath;

    private readonly string $logPath;

    private Process $process;

    private int $port;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        private readonly string $mode = 'accept',
        private readonly array $options = [],
        ?int $port = null,
    ) {
        $this->port = $port ?? self::findFreePort();
        $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .'rc246-notification-infrastructure';

        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Impossible de créer le répertoire temporaire SMTP.');
        }

        $directory = $root.DIRECTORY_SEPARATOR.bin2hex(random_bytes(12));

        if (! @mkdir($directory, 0700)) {
            throw new RuntimeException('Impossible de créer le répertoire SMTP du scénario.');
        }

        $this->directory = $directory;
        $this->specPath = $directory.DIRECTORY_SEPARATOR.'smtp-spec.json';
        $this->logPath = $directory.DIRECTORY_SEPARATOR.'messages.jsonl';
        $spec = [
            'host' => '127.0.0.1',
            'port' => $this->port,
            'mode' => $this->mode,
            'options' => $this->options,
            'log_path' => $this->logPath,
        ];
        $encoded = json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->specPath, $encoded, LOCK_EX);
        @chmod($this->specPath, 0600);
        $this->process = new Process(
            [PHP_BINARY, base_path('tests/Support/Infrastructure/programmable-smtp-server.php'), $this->specPath],
            base_path(),
            null,
            null,
            120,
        );
    }

    public function port(): int
    {
        return $this->port;
    }

    public function start(): void
    {
        $this->process->start();

        $deadline = microtime(true) + 5.0;

        do {
            if (! $this->process->isRunning()) {
                throw new RuntimeException(sprintf(
                    'Le serveur SMTP programmable s’est arrêté au démarrage (code %d).',
                    $this->process->getExitCode() ?? -1,
                ));
            }

            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);

            if (is_resource($socket)) {
                fclose($socket);

                return;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        $this->stop();

        throw new RuntimeException('Le serveur SMTP programmable n’a pas ouvert son port.');
    }

    public function stop(): void
    {
        if ($this->process->isRunning()) {
            $this->process->stop(1.0, 9);
        }

        $this->cleanupDirectory();
    }

    public function cleanupDirectory(): void
    {
        try {
            if (is_file($this->logPath)) {
                @unlink($this->logPath);
            }

            if (is_file($this->specPath)) {
                @unlink($this->specPath);
            }

            if (is_dir($this->directory)) {
                @rmdir($this->directory);
            }
        } catch (Throwable) {
            // Nettoyage best effort du répertoire temporaire privé.
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messages(): array
    {
        if (! is_file($this->logPath)) {
            return [];
        }

        $lines = file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if (! is_array($lines)) {
            return [];
        }

        $messages = [];

        foreach ($lines as $line) {
            try {
                $decoded = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }

            if (is_array($decoded)) {
                $messages[] = $decoded;
            }
        }

        return $messages;
    }

    public function count(): int
    {
        return count($this->messages());
    }

    public function waitForCount(int $expected, float $timeoutSeconds = 5.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if ($this->count() >= $expected) {
                return;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException(sprintf(
            'Le serveur SMTP programmable a reçu %d message(s) au lieu de %d.',
            $this->count(),
            $expected,
        ));
    }

    public static function findFreePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if (! is_resource($socket)) {
            throw new RuntimeException('Aucun port local libre disponible.');
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if (! is_string($name) || ! str_contains($name, ':')) {
            throw new RuntimeException('Port local libre illisible.');
        }

        $port = (int) substr($name, strrpos($name, ':') + 1);

        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Port local libre invalide.');
        }

        return $port;
    }
}
