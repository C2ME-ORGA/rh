<?php

namespace Tests\Support\Infrastructure;

interface RedisTestClient
{
    public function ping(): void;

    /**
     * @return array<string, mixed>
     */
    public function infoServer(): array;

    public function selectDatabase(int $database): void;

    public function flushDatabase(): void;

    public function close(): void;
}
