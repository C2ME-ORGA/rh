<?php

namespace Tests\Support\Infrastructure;

use JsonException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class QueueWorkerProcess
{
    private Process $process;

    private float $startedAt = 0.0;

    private bool $started = false;

    private bool $timedOut = false;

    /**
     * @param  array<string, string>  $environment
     */
    public function __construct(
        private readonly string $queue,
        private readonly array $environment = [],
        private readonly int $timeoutSeconds = 60,
        private readonly int $processTimeoutSeconds = 120,
        int $tries = 1,
        int $workerTimeout = 60,
        int $sleep = 0,
    ) {
        $spec = [
            'connection' => 'redis',
            'queue' => $queue,
            'tries' => $tries,
            'timeout' => $workerTimeout,
            'sleep' => $sleep,
            'memory' => 256,
            'stop_when_empty' => true,
        ];
        $encoded = base64_encode(json_encode($spec, JSON_THROW_ON_ERROR));
        $this->process = new Process(
            [PHP_BINARY, base_path('tests/Support/Infrastructure/queue-worker.php'), $encoded],
            base_path(),
            InfrastructureEnvironment::processEnvironment($environment),
            null,
            $processTimeoutSeconds,
        );
    }

    public function start(): void
    {
        $this->startedAt = microtime(true);
        $this->started = true;
        $this->process->start();
    }

    public function isRunning(): bool
    {
        if (! $this->started) {
            return false;
        }

        try {
            return $this->process->isRunning();
        } catch (ProcessTimedOutException) {
            $this->timedOut = true;

            if ($this->process->isRunning()) {
                $this->process->stop(1.0, 9);
            }

            return false;
        }
    }

    public function wait(): self
    {
        if (! $this->started) {
            $this->start();
        }

        try {
            $this->process->wait();
        } catch (ProcessTimedOutException) {
            $this->timedOut = true;
            $this->process->stop(1.0, 9);
        }

        return $this;
    }

    public function terminate(string $reason = 'test_terminated'): self
    {
        if ($this->started && $this->process->isRunning()) {
            $this->process->stop(1.0, 9);
        }

        return $this;
    }

    public function elapsedMilliseconds(): float
    {
        return $this->startedAt > 0
            ? max(0, (microtime(true) - $this->startedAt) * 1000)
            : 0.0;
    }

    /**
     * @return array{
     *     exit_code: int,
     *     timed_out: bool,
     *     duration_ms: float,
     *     processed_jobs: int,
     *     failed_jobs: int,
     *     exception_count: int,
     *     peak_memory_bytes: int,
     *     error_class: string|null,
     *     probe_errors: list<array<string, mixed>>,
     *     probe_error_count: int,
     *     first_job_started_at: float|null,
     *     last_job_processed_at: float|null,
     *     finalization_sql_ms: float,
     *     finalization_updates: int
     * }
     */
    public function result(): array
    {
        $exitCode = $this->process->getExitCode() ?? 255;
        $stdout = trim($this->process->getOutput());
        $decoded = null;

        if ($stdout !== '') {
            try {
                $candidate = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);

                if (is_array($candidate)) {
                    $decoded = $candidate;
                }
            } catch (JsonException) {
                $decoded = null;
            }
        }

        return [
            'exit_code' => (int) ($decoded['exit_code'] ?? $exitCode),
            'timed_out' => $this->timedOut,
            'duration_ms' => round($this->elapsedMilliseconds(), 3),
            'processed_jobs' => (int) ($decoded['processed_jobs'] ?? 0),
            'failed_jobs' => (int) ($decoded['failed_jobs'] ?? 0),
            'exception_count' => (int) ($decoded['exception_count'] ?? 0),
            'peak_memory_bytes' => (int) ($decoded['peak_memory_bytes'] ?? 0),
            'error_class' => is_string($decoded['error_class'] ?? null)
                ? $decoded['error_class']
                : ($decoded === null && $stdout !== '' ? 'invalid_worker_output' : null),
            'probe_errors' => is_array($decoded['probe_errors'] ?? null)
                ? array_slice($decoded['probe_errors'], 0, 10)
                : [],
            'probe_error_count' => (int) ($decoded['probe_error_count'] ?? 0),
            'first_job_started_at' => is_numeric($decoded['first_job_started_at'] ?? null)
                ? (float) $decoded['first_job_started_at']
                : null,
            'last_job_processed_at' => is_numeric($decoded['last_job_processed_at'] ?? null)
                ? (float) $decoded['last_job_processed_at']
                : null,
            'finalization_sql_ms' => round((float) ($decoded['finalization_sql_ms'] ?? 0), 3),
            'finalization_updates' => (int) ($decoded['finalization_updates'] ?? 0),
        ];
    }
}
