<?php

namespace Tests\Support\Infrastructure;

final readonly class ContainerCommandResult
{
    public function __construct(
        public bool $successful,
        public string $output = '',
        public string $errorOutput = '',
        public int $exitCode = 255,
    ) {}
}
