<?php

namespace Tests\Support\Infrastructure;

use Symfony\Component\Process\Process;
use Throwable;

final class DockerCli implements ContainerRuntime
{
    public function run(array $arguments): ContainerCommandResult
    {
        try {
            $process = new Process(
                ['docker', ...array_values($arguments)],
                base_path(),
                null,
                null,
                30,
            );
            $process->run();

            return new ContainerCommandResult(
                successful: $process->isSuccessful(),
                output: $process->getOutput(),
                errorOutput: $process->getErrorOutput(),
                exitCode: $process->getExitCode() ?? 255,
            );
        } catch (Throwable) {
            return new ContainerCommandResult(false);
        }
    }
}
