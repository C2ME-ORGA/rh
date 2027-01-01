<?php

namespace Tests\Support\Infrastructure;

use Throwable;

final class RedisServiceControl
{
    public const string ROLE_LABEL = 'rh-c2me.test.role';

    public const string ROLE_VALUE = 'notifications-e-redis';

    private const string CONTAINER_REDIS_PORT = '6379/tcp';

    private readonly string $container;

    private readonly string $host;

    private readonly int $port;

    private readonly ContainerRuntime $runtime;

    private readonly RedisTestClientFactory $redis;

    public function __construct(
        ?string $container = null,
        ?string $host = null,
        ?int $port = null,
        ?ContainerRuntime $runtime = null,
        ?RedisTestClientFactory $redis = null,
    ) {
        $container ??= InfrastructureEnvironment::redisContainer();
        $host ??= InfrastructureEnvironment::redisHost();
        $port ??= InfrastructureEnvironment::redisPort();

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $container) !== 1) {
            throw new RedisIsolationException('Référence de conteneur Redis de test invalide.');
        }

        if (trim($host) === '' || $port < 1 || $port > 65535) {
            throw new RedisIsolationException('Point de connexion Redis de test invalide.');
        }

        $this->container = $container;
        $this->host = trim($host);
        $this->port = $port;
        $this->runtime = $runtime ?? new DockerCli;
        $this->redis = $redis ?? new PhpRedisTestClientFactory;
    }

    public static function fromEnvironment(): self
    {
        return new self;
    }

    public function stop(): void
    {
        $inspection = $this->inspectContainer();

        if (! $inspection['running']) {
            return;
        }

        $containerId = $inspection['id'];
        $this->assertLiveRuntimeBinding($containerId);
        $this->runContainerCommand(['stop', '-t', '2', $containerId], 'stop');
        $this->waitUntilUnavailable();
    }

    public function start(): void
    {
        $inspection = $this->inspectContainer();
        $containerId = $inspection['id'];

        if (! $inspection['running']) {
            $this->runContainerCommand(['start', $containerId], 'start');
        }

        $this->waitUntilAvailable();

        $afterStart = $this->inspectContainer($containerId);

        if ($afterStart['id'] !== $containerId || ! $afterStart['running']) {
            throw new RedisIsolationException('Le conteneur Redis de test n’est pas actif après démarrage.');
        }

        $this->assertLiveRuntimeBinding($containerId);
    }

    public function restart(): void
    {
        $this->stop();
        $this->start();
    }

    public function isRunning(): bool
    {
        try {
            return $this->inspectContainer()['running'];
        } catch (Throwable) {
            return false;
        }
    }

    public function isAvailable(): bool
    {
        $client = null;

        try {
            $client = $this->redis->connect($this->host, $this->port, 0);
            $client->ping();

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            $client?->close();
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

        throw new RedisIsolationException('Le Redis temporaire de test n’est pas redevenu disponible.');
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

        throw new RedisIsolationException('Le Redis temporaire de test est resté disponible après interruption.');
    }

    /**
     * Vérifie que le conteneur marqué et la connexion Redis utilisée par les
     * tests désignent le même processus avant toute suite E.
     */
    public function assertIsolatedTestInstance(): void
    {
        $this->assertIsolatedRunningInstance();
    }

    public function flushDatabases(): void
    {
        $isolated = $this->assertIsolatedRunningInstance();
        $expectedRunId = $isolated['run_id'];
        $containerId = $isolated['id'];
        $clients = [];

        try {
            foreach ([0, 1] as $database) {
                $client = $this->connectClient($database);
                $clients[$database] = $client;

                if (! hash_equals($expectedRunId, $this->clientRunId($client))) {
                    throw new RedisIsolationException(
                        'Correspondance entre le conteneur Redis et la connexion de test non démontrée : FLUSHDB refusé.',
                    );
                }
            }

            $inspection = $this->inspectContainer($containerId);

            if (
                $inspection['id'] !== $containerId
                || ! $inspection['running']
                || ! hash_equals($expectedRunId, $this->containerRunId($containerId))
            ) {
                throw new RedisIsolationException(
                    'Conteneur Redis de test modifié avant FLUSHDB : opération destructive refusée.',
                );
            }

            foreach ($clients as $client) {
                if (! hash_equals($expectedRunId, $this->clientRunId($client))) {
                    throw new RedisIsolationException(
                        'Correspondance entre le conteneur Redis et la connexion de test perdue : FLUSHDB refusé.',
                    );
                }

                try {
                    $client->flushDatabase();
                } catch (Throwable) {
                    throw new RedisIsolationException('FLUSHDB sur l’instance Redis de test impossible.');
                }
            }
        } finally {
            foreach ($clients as $client) {
                $client->close();
            }
        }
    }

    public function version(): string
    {
        $client = $this->connectClient(0);

        try {
            try {
                $info = $client->infoServer();
            } catch (Throwable) {
                throw new RedisIsolationException('Version Redis illisible.');
            }

            $version = $info['redis_version'] ?? null;

            if (! is_string($version) || $version === '') {
                throw new RedisIsolationException('Version Redis illisible.');
            }

            return $version;
        } finally {
            $client->close();
        }
    }

    /**
     * @return array{id: string, running: bool}
     */
    private function inspectContainer(?string $reference = null): array
    {
        $result = $this->runtime->run([
            'inspect',
            '--type',
            'container',
            '--format',
            '{{json .}}',
            $reference ?? $this->container,
        ]);

        if (! $result->successful) {
            throw new RedisIsolationException('Conteneur Redis de test introuvable ou inspection impossible.');
        }

        try {
            $containers = json_decode(trim($result->output), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RedisIsolationException('Identité du conteneur Redis de test illisible.');
        }

        if (! is_array($containers)) {
            throw new RedisIsolationException('Identité du conteneur Redis de test invalide.');
        }

        $id = $containers['Id'] ?? null;
        $state = $containers['State'] ?? null;
        $config = $containers['Config'] ?? null;
        $network = $containers['NetworkSettings'] ?? null;

        if (! is_string($id) || preg_match('/^[0-9a-f]{64}$/i', $id) !== 1) {
            throw new RedisIsolationException('Identité du conteneur Redis de test invalide.');
        }

        $running = is_array($state) && is_bool($state['Running'] ?? null)
            ? $state['Running']
            : null;

        if (! is_bool($running)) {
            throw new RedisIsolationException('État du conteneur Redis de test illisible.');
        }

        $labels = is_array($config) && is_array($config['Labels'] ?? null)
            ? $config['Labels']
            : null;

        if ($labels === null || ($labels[self::ROLE_LABEL] ?? null) !== self::ROLE_VALUE) {
            throw new RedisIsolationException(
                'Conteneur Redis non autorisé : marqueur d’isolation absent ou incorrect.',
            );
        }

        $bindings = $this->portBindings($network, $containers, $running);

        if (! is_array($bindings) || ! $this->hasExpectedPortBinding($bindings)) {
            throw new RedisIsolationException(
                'Correspondance entre le conteneur Redis et le point de connexion de test non démontrée.',
            );
        }

        return [
            'id' => strtolower($id),
            'running' => $running,
        ];
    }

    /**
     * Un conteneur arrêté ne publie plus de mapping actif dans
     * NetworkSettings.Ports ; son HostConfig.PortBindings conserve le mapping
     * configuré. Un conteneur actif doit toujours présenter le mapping actif.
     *
     * @param  array<string, mixed>|null  $network
     * @param  array<string, mixed>  $container
     * @return array<int|string, mixed>|null
     */
    private function portBindings(
        ?array $network,
        array $container,
        bool $running,
    ): ?array {
        if ($running) {
            $ports = is_array($network) && is_array($network['Ports'] ?? null)
                ? $network['Ports']
                : null;

            return is_array($ports) && is_array($ports[self::CONTAINER_REDIS_PORT] ?? null)
                ? $ports[self::CONTAINER_REDIS_PORT]
                : null;
        }

        $hostConfig = $container['HostConfig'] ?? null;
        $portBindings = is_array($hostConfig) && is_array($hostConfig['PortBindings'] ?? null)
            ? $hostConfig['PortBindings']
            : null;

        return is_array($portBindings)
            && is_array($portBindings[self::CONTAINER_REDIS_PORT] ?? null)
                ? $portBindings[self::CONTAINER_REDIS_PORT]
                : null;
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     */
    private function hasExpectedPortBinding(array $bindings): bool
    {
        foreach ($bindings as $binding) {
            if (! is_array($binding)) {
                continue;
            }

            $hostIp = $binding['HostIp'] ?? null;
            $hostPort = $binding['HostPort'] ?? null;

            if (! is_string($hostIp) || ! is_string($hostPort)) {
                continue;
            }

            if ($hostPort === (string) $this->port && $this->hostMatchesBinding($hostIp)) {
                return true;
            }
        }

        return false;
    }

    private function hostMatchesBinding(string $hostIp): bool
    {
        $host = strtolower(trim($this->host));
        $host = trim($host, '[]');
        $bindingHost = strtolower(trim($hostIp));
        $bindingHost = trim($bindingHost, '[]');

        if ($bindingHost === '') {
            return $this->isLoopbackHost($host);
        }

        if ($bindingHost === $host) {
            return true;
        }

        return $this->isLoopbackHost($host)
            && in_array($bindingHost, ['0.0.0.0', '::'], true);
    }

    private function isLoopbackHost(string $host): bool
    {
        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    /**
     * @return array{id: string, run_id: string}
     */
    private function assertIsolatedRunningInstance(): array
    {
        $inspection = $this->inspectContainer();

        if (! $inspection['running']) {
            throw new RedisIsolationException(
                'Conteneur Redis de test arrêté : isolation non démontrée et opération destructive refusée.',
            );
        }

        return [
            'id' => $inspection['id'],
            'run_id' => $this->assertLiveRuntimeBinding($inspection['id']),
        ];
    }

    private function assertLiveRuntimeBinding(string $containerId): string
    {
        $containerRunId = $this->containerRunId($containerId);
        $client = $this->connectClient(0);

        try {
            $clientRunId = $this->clientRunId($client);

            if (! hash_equals($containerRunId, $clientRunId)) {
                throw new RedisIsolationException(
                    'Correspondance entre le conteneur Redis et la connexion de test non démontrée.',
                );
            }
        } finally {
            $client->close();
        }

        return $containerRunId;
    }

    private function containerRunId(string $containerId): string
    {
        $result = $this->runtime->run(['exec', $containerId, 'redis-cli', 'INFO', 'server']);

        if (! $result->successful) {
            throw new RedisIsolationException('Identité Redis du conteneur de test illisible.');
        }

        $runId = null;

        foreach (preg_split('/\r\n|\r|\n/', $result->output) ?: [] as $line) {
            $trimmed = trim($line);

            if (str_starts_with($trimmed, 'run_id:')) {
                $runId = trim(substr($trimmed, 7));

                break;
            }
        }

        if (! is_string($runId) || preg_match('/^[0-9a-f]{40}$/i', $runId) !== 1) {
            throw new RedisIsolationException('Identité Redis du conteneur de test illisible.');
        }

        return $runId;
    }

    private function connectClient(int $database): RedisTestClient
    {
        try {
            return $this->redis->connect($this->host, $this->port, $database);
        } catch (Throwable) {
            throw new RedisIsolationException(
                'Connexion à l’instance Redis de test impossible ou non vérifiable.',
            );
        }
    }

    private function clientRunId(RedisTestClient $client): string
    {
        try {
            $info = $client->infoServer();
        } catch (Throwable) {
            throw new RedisIsolationException('Identité de l’instance Redis de test illisible.');
        }

        $runId = $info['run_id'] ?? null;

        if (! is_string($runId) || preg_match('/^[0-9a-f]{40}$/i', $runId) !== 1) {
            throw new RedisIsolationException('Identité de l’instance Redis de test illisible.');
        }

        return $runId;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runContainerCommand(array $arguments, string $operation): void
    {
        $result = $this->runtime->run($arguments);

        if (! $result->successful) {
            throw new RedisIsolationException(sprintf(
                'Commande Docker %s du conteneur Redis de test échouée (code %d).',
                $operation,
                $result->exitCode,
            ));
        }
    }
}
