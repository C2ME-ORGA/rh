<?php

namespace Tests\Fixtures\Infrastructure;

use Closure;
use RuntimeException;
use Tests\Support\Infrastructure\RedisTestClient;
use Tests\Support\Infrastructure\RedisTestClientFactory;

final class FakeRedisTestClientFactory implements RedisTestClientFactory
{
    /**
     * @var list<array{host: string, port: int, database: int}>
     */
    public array $connections = [];

    /**
     * @var list<FakeRedisTestClient>
     */
    public array $clients = [];

    /**
     * @param  Closure(string, int, int): ?FakeRedisTestClient  $connector
     */
    public function __construct(
        private readonly Closure $connector,
    ) {}

    public function connect(string $host, int $port, int $database): RedisTestClient
    {
        $this->connections[] = [
            'host' => $host,
            'port' => $port,
            'database' => $database,
        ];

        $client = ($this->connector)($host, $port, $database);

        if (! $client instanceof FakeRedisTestClient) {
            throw new RuntimeException('Connexion Redis factice indisponible.');
        }

        $client->selectDatabase($database);
        $this->clients[] = $client;

        return $client;
    }
}
