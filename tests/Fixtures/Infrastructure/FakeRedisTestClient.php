<?php

namespace Tests\Fixtures\Infrastructure;

use RuntimeException;
use Tests\Support\Infrastructure\RedisTestClient;

final class FakeRedisTestClient implements RedisTestClient
{
    /**
     * @var list<int>
     */
    public array $selectedDatabases = [];

    /**
     * @var list<int>
     */
    public array $flushedDatabases = [];

    public int $closeCount = 0;

    private ?int $selectedDatabase = null;

    public function __construct(
        private readonly string $runId,
        private readonly bool $available = true,
        private readonly bool $failInfo = false,
    ) {}

    public function ping(): void
    {
        if (! $this->available) {
            throw new RuntimeException('Redis indisponible.');
        }
    }

    public function infoServer(): array
    {
        if (! $this->available || $this->failInfo) {
            throw new RuntimeException('Informations indisponibles.');
        }

        return [
            'run_id' => $this->runId,
            'redis_version' => '8.10.3',
        ];
    }

    public function selectDatabase(int $database): void
    {
        if (! $this->available) {
            throw new RuntimeException('Redis indisponible.');
        }

        $this->selectedDatabase = $database;
        $this->selectedDatabases[] = $database;
    }

    public function flushDatabase(): void
    {
        if (! $this->available || $this->selectedDatabase === null) {
            throw new RuntimeException('FLUSHDB impossible.');
        }

        $this->flushedDatabases[] = $this->selectedDatabase;
    }

    public function close(): void
    {
        $this->closeCount++;
    }
}
