<?php

namespace Tests\Support\Infrastructure;

use Redis;
use RuntimeException;
use Throwable;

final class PhpRedisTestClient implements RedisTestClient
{
    public function __construct(
        private readonly Redis $client,
    ) {}

    public function ping(): void
    {
        if ($this->client->ping() === false) {
            throw new RuntimeException('Instance Redis temporaire indisponible.');
        }
    }

    public function infoServer(): array
    {
        $info = $this->client->info('server');

        if (! is_array($info)) {
            throw new RuntimeException('Informations serveur Redis illisibles.');
        }

        return $info;
    }

    public function selectDatabase(int $database): void
    {
        if (! $this->client->select($database)) {
            throw new RuntimeException('Base Redis de test inaccessible.');
        }
    }

    public function flushDatabase(): void
    {
        if (! $this->client->flushDB()) {
            throw new RuntimeException('Nettoyage de la base Redis de test impossible.');
        }
    }

    public function close(): void
    {
        try {
            $this->client->close();
        } catch (Throwable) {
            // Fermeture best effort d'une connexion temporaire.
        }
    }
}
