<?php

namespace Tests\Support\Infrastructure;

interface ContainerRuntime
{
    /**
     * @param  list<string>  $arguments
     */
    public function run(array $arguments): ContainerCommandResult;
}
