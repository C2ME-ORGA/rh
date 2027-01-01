<?php

namespace Tests\Fixtures\Infrastructure;

use Closure;
use Tests\Support\Infrastructure\ContainerCommandResult;
use Tests\Support\Infrastructure\ContainerRuntime;

final class FakeContainerRuntime implements ContainerRuntime
{
    /**
     * @var list<list<string>>
     */
    public array $calls = [];

    /**
     * @param  Closure(list<string>): ContainerCommandResult  $handler
     */
    public function __construct(
        private readonly Closure $handler,
    ) {}

    public function run(array $arguments): ContainerCommandResult
    {
        $this->calls[] = $arguments;

        return ($this->handler)($arguments);
    }
}
