<?php

namespace Tests\Support\Infrastructure;

use Redis;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final readonly class RedisServiceControl
{
    private string $container;

    private string $host;

    private int $port;

    public function __construct(
        ?string $container = null,
        ?string $host = null,
        ?int $port = null,
    ) {
        $this->container = $container ?? InfrastructureEnvironment::redisContainer();
        $this->host = $host ?? InfrastructureEnvironment::redisHost();
        $this->port = $port ?? InfrastructureEnvironment::redisPort();
    }

    public static function fromEnvironment(): self
    {
        return new self;
    }

    public function stop(): void
    {
        if (! $this->isRunning()) {
            return;
        }

        $this->docker(['stop', '-t', '2', $this->container]);
        $this->waitUntilUnavailable();
    }

    public function start(): void
    {
        if (! $this->isRunning()) {
            $this->docker(['start', $this->container]);
        }

        $this->waitUntilAvailable();
    }

    public function restart(): void
    {
        $this->stop();
        $this->start();
    }

    public function isRunning(): bool
    {
        $process = $this->dockerProcess(['inspect', '-f', '{{.State.Running}}', $this->container]);
        $process->run();

        return $process->isSuccessful() && trim($process->getOutput()) === 'true';
    }

    public function isAvailable(): bool
    {
        try {
            $client = $this->client();
            $client->ping();
            $client->close();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function waitUntilAvailable(float $timeoutSeconds = 10.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if ($this->isAvailable()) {
                return;
            }

            usleep(100_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('Le Redis temporaire de test n’est pas redevenu disponible.');
    }

    public function waitUntilUnavailable(float $timeoutSeconds = 10.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if (! $this->isAvailable()) {
                return;
            }

            usleep(100_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('Le Redis temporaire de test est resté disponible après interruption.');
    }

    public function flushDatabases(): void
    {
        foreach ([0, 1] as $database) {
            $client = $this->client($database);

            try {
                $client->flushDB();
            } finally {
                $client->close();
            }
        }
    }

    public function version(): string
    {
        $client = $this->client();

        try {
            $info = $client->info('server');
            $version = is_array($info) ? ($info['redis_version'] ?? null) : null;

            if (! is_string($version) || $version === '') {
                throw new RuntimeException('Version Redis illisible.');
            }

            return $version;
        } finally {
            $client->close();
        }
    }

    private function client(int $database = 0): Redis
    {
        $client = new Redis;
        $client->setOption(Redis::OPT_READ_TIMEOUT, 1.0);
        $client->connect($this->host, $this->port, 0.5);
        $client->select($database);

        return $client;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function docker(array $arguments): string
    {
        $process = $this->dockerProcess($arguments);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'Commande Docker %s échouée (code %d).',
                $arguments[0],
                $process->getExitCode() ?? -1,
            ));
        }

        return $process->getOutput();
    }

    /**
     * @param  list<string>  $arguments
     */
    private function dockerProcess(array $arguments): Process
    {
        return new Process(
            ['docker', ...$arguments],
            base_path(),
            null,
            null,
            30,
        );
    }
}
