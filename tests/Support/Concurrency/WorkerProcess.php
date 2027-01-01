<?php

namespace Tests\Support\Concurrency;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

final class WorkerProcess
{
    private float $startedAt = 0.0;

    private bool $timedOut = false;

    private ?WorkerResult $result = null;

    private readonly Process $process;

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, string>  $environment
     */
    public function __construct(
        private readonly ScenarioContext $context,
        private readonly string $workerId,
        private readonly string $operation,
        string $specPath,
        int $timeoutSeconds,
        array $environment = [],
    ) {
        $workerScript = base_path('tests/Support/Concurrency/worker.php');

        $this->process = new Process(
            [PHP_BINARY, $workerScript, $specPath],
            base_path(),
            array_merge([
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => self::environmentValue('SQL_INTEGRATION_ENGINE') ?? 'mysql',
                'DB_DATABASE' => 'rh_c2me_test',
                'DB_URL' => '',
                'SQL_INTEGRATION_ENGINE' => self::environmentValue('SQL_INTEGRATION_ENGINE') ?? '',
                'SQL_INTEGRATION_VERSION' => self::environmentValue('SQL_INTEGRATION_VERSION') ?? '',
                'SQL_INTEGRATION_AUTHORIZATION_TOKEN' => self::environmentValue('SQL_INTEGRATION_AUTHORIZATION_TOKEN') ?? '',
                'QUEUE_CONNECTION' => 'sync',
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'MAIL_MAILER' => 'array',
            ], $environment),
            null,
            $timeoutSeconds,
        );
    }

    public function start(): void
    {
        try {
            $this->startedAt = microtime(true);
            $this->process->start();
        } catch (Throwable $exception) {
            throw new RuntimeException('Impossible de démarrer un processus PHP de concurrence.', 0, $exception);
        }
    }

    public function poll(): bool
    {
        if ($this->result instanceof WorkerResult) {
            return false;
        }

        try {
            return $this->process->isRunning();
        } catch (ProcessTimedOutException) {
            $this->timedOut = true;
            $this->stopProcess();

            return false;
        }
    }

    /**
     * @param  array<string, int|string|null>  $metadata
     */
    public function terminate(string $reason, array $metadata = []): WorkerResult
    {
        if ($this->result instanceof WorkerResult) {
            return $this->result;
        }

        $this->stopProcess();
        $exitCode = $this->process->getExitCode() ?? 255;

        return $this->result = WorkerResult::terminated(
            scenarioId: $this->context->scenarioId,
            workerId: $this->workerId,
            operation: $this->operation,
            reason: $reason,
            exitCode: $exitCode,
            durationMilliseconds: $this->elapsedMilliseconds(),
            metadata: $metadata,
        );
    }

    /**
     * @param  array<string, int|string|null>  $metadata
     */
    public function collect(array $metadata = []): WorkerResult
    {
        if ($this->result instanceof WorkerResult) {
            return $this->result;
        }

        if ($this->poll()) {
            throw new RuntimeException('Collecte impossible tant que le worker est actif.');
        }

        if ($this->timedOut) {
            return $this->result = WorkerResult::terminated(
                scenarioId: $this->context->scenarioId,
                workerId: $this->workerId,
                operation: $this->operation,
                reason: 'process_timeout',
                exitCode: $this->process->getExitCode() ?? 255,
                durationMilliseconds: $this->elapsedMilliseconds(),
                metadata: $metadata,
            );
        }

        $exitCode = $this->process->getExitCode() ?? 255;

        return $this->result = WorkerResult::fromOutput(
            scenarioId: $this->context->scenarioId,
            workerId: $this->workerId,
            operation: $this->operation,
            exitCode: $exitCode,
            stdout: $this->process->getOutput(),
            stderr: $this->process->getErrorOutput(),
        );
    }

    public function isTerminated(): bool
    {
        return $this->result instanceof WorkerResult || ! $this->poll();
    }

    public function result(): ?WorkerResult
    {
        return $this->result;
    }

    private function stopProcess(): void
    {
        if (! $this->process->isRunning()) {
            return;
        }

        try {
            $this->process->stop(1.0, 9);

            if ($this->process->isRunning()) {
                $this->process->stop(1.0, 9);
            }
        } catch (Throwable $exception) {
            if ($this->process->isRunning()) {
                throw new RuntimeException(
                    'Le processus PHP de concurrence n’a pas pu être arrêté.',
                    0,
                    $exception,
                );
            }
        }

        if ($this->process->isRunning()) {
            throw new RuntimeException('Le processus PHP de concurrence est toujours actif après son arrêt.');
        }
    }

    private function elapsedMilliseconds(): float
    {
        return $this->startedAt > 0
            ? max(0, (microtime(true) - $this->startedAt) * 1000)
            : 0;
    }

    private static function environmentValue(string $name): ?string
    {
        $value = getenv($name);

        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
