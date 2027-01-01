<?php

namespace Tests\Support\Infrastructure;

interface RedisTestClientFactory
{
    public function connect(string $host, int $port, int $database): RedisTestClient;
}
