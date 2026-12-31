<?php

namespace Tests\Support\Concurrency;

use JsonException;

final readonly class WorkerResult
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public string $scenarioId,
        public string $workerId,
        public string $operation,
        public string $result,
        public ?string $errorCode,
        public float $durationMilliseconds,
        public int $exitCode,
        public ?int $processId,
        public ?int $connectionId,
        public int $stdoutBytes,
        public int $stderrBytes,
        public array $data = [],
    ) {}

    /**
     * @param  array<string, mixed>  $output
     */
    public static function fromOutput(
        string $scenarioId,
        string $workerId,
        string $operation,
        int $exitCode,
        string $stdout,
        string $stderr,
    ): self {
        try {
            $decoded = json_decode(trim($stdout), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new self(
                scenarioId: $scenarioId,
                workerId: $workerId,
                operation: $operation,
                result: 'invalid_worker_output',
                errorCode: 'invalid_worker_output',
                durationMilliseconds: 0.0,
                exitCode: $exitCode,
                processId: null,
                connectionId: null,
                stdoutBytes: strlen($stdout),
                stderrBytes: strlen($stderr),
            );
        }

        if (
            ! is_array($decoded)
            || ($decoded['scenario_id'] ?? null) !== $scenarioId
            || ($decoded['worker_id'] ?? null) !== $workerId
            || ($decoded['operation'] ?? null) !== $operation
            || ! is_string($decoded['result'] ?? null)
            || ! is_array($decoded['data'] ?? null)
        ) {
            return new self(
                scenarioId: $scenarioId,
                workerId: $workerId,
                operation: $operation,
                result: 'invalid_worker_output',
                errorCode: 'invalid_worker_output',
                durationMilliseconds: 0.0,
                exitCode: $exitCode,
                processId: null,
                connectionId: null,
                stdoutBytes: strlen($stdout),
                stderrBytes: strlen($stderr),
            );
        }

        $errorCode = $decoded['error_code'] ?? null;
        $duration = $decoded['duration_ms'] ?? null;
        $processId = $decoded['pid'] ?? null;
        $connectionId = $decoded['connection_id'] ?? null;

        if (
            ($errorCode !== null && ! is_string($errorCode))
            || (! is_int($duration) && ! is_float($duration))
            || ! is_int($processId)
            || ! is_int($connectionId)
            || $duration < 0
            || $processId < 1
            || $connectionId < 1
        ) {
            return new self(
                scenarioId: $scenarioId,
                workerId: $workerId,
                operation: $operation,
                result: 'invalid_worker_output',
                errorCode: 'invalid_worker_output',
                durationMilliseconds: 0.0,
                exitCode: $exitCode,
                processId: null,
                connectionId: null,
                stdoutBytes: strlen($stdout),
                stderrBytes: strlen($stderr),
            );
        }

        if ($exitCode !== 0 && $errorCode === null) {
            $errorCode = 'worker_exit_nonzero';
        }

        return new self(
            scenarioId: $scenarioId,
            workerId: $workerId,
            operation: $operation,
            result: $decoded['result'],
            errorCode: $errorCode,
            durationMilliseconds: (float) $duration,
            exitCode: $exitCode,
            processId: $processId,
            connectionId: $connectionId,
            stdoutBytes: strlen($stdout),
            stderrBytes: strlen($stderr),
            data: $decoded['data'],
        );
    }

    /**
     * @param  array<string, int|string|null>  $metadata
     */
    public static function terminated(
        string $scenarioId,
        string $workerId,
        string $operation,
        string $reason,
        int $exitCode,
        float $durationMilliseconds,
        array $metadata,
    ): self {
        $processId = $metadata['pid'] ?? null;
        $connectionId = $metadata['connection_id'] ?? null;

        return new self(
            scenarioId: $scenarioId,
            workerId: $workerId,
            operation: $operation,
            result: $reason,
            errorCode: $reason,
            durationMilliseconds: max(0, $durationMilliseconds),
            exitCode: $exitCode,
            processId: is_int($processId) ? $processId : null,
            connectionId: is_int($connectionId) ? $connectionId : null,
            stdoutBytes: 0,
            stderrBytes: 0,
        );
    }

    /**
     * The report intentionally omits raw process output and arbitrary exception messages.
     *
     * @return array<string, mixed>
     */
    public function toReport(): array
    {
        return [
            'worker_id' => $this->workerId,
            'operation' => $this->operation,
            'result' => $this->result,
            'error_code' => $this->errorCode,
            'duration_ms' => round($this->durationMilliseconds, 3),
            'exit_code' => $this->exitCode,
            'pid' => $this->processId,
            'sql_connection_id' => $this->connectionId,
            'stdout_bytes' => $this->stdoutBytes,
            'stderr_bytes' => $this->stderrBytes,
            'data' => $this->data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->toReport() + [
            'scenario_id' => $this->scenarioId,
        ];
    }
}
