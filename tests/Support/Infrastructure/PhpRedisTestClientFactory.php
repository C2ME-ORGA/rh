<?php

namespace Tests\Support\Infrastructure;

use Redis;
use RuntimeException;
use Throwable;

final class PhpRedisTestClientFactory implements RedisTestClientFactory
{
    public function connect(string $host, int $port, int $database): RedisTestClient
    {
        $client = new Redis;
        $client->setOption(Redis::OPT_READ_TIMEOUT, 1.0);

        try {
            $client->connect($host, $port, 0.5);

            $adapter = new PhpRedisTestClient($client);
            $adapter->selectDatabase($database);

            return $adapter;
        } catch (Throwable $exception) {
            try {
                $client->close();
            } catch (Throwable) {
                // Fermeture best effort après échec de connexion.
            }

            throw new RuntimeException('Connexion à l’instance Redis temporaire impossible.', 0, $exception);
        }
    }
}
