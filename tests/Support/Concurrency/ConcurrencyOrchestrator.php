<?php

namespace Tests\Support\Concurrency;

use RuntimeException;
use Throwable;

final class ConcurrencyOrchestrator
{
    /**
     * @var array<string, WorkerProcess>
     */
    private array $workers = [];

    /**
     * @var array<string, WorkerResult>
     */
    private array $results = [];

    /**
     * @var array<string, array<string, array<string, int|string|null>>>
     */
    private array $gateMetadata = [];

    private readonly ProcessBarrier $barrier;

    private float $startedAt = 0.0;

    public function __construct(
        public readonly ScenarioContext $context,
        public readonly ConcurrencyProfile $profile,
        private readonly string $engine,
        private readonly string $serverVersion,
    ) {
        $this->barrier = new ProcessBarrier($context->directory);
    }

    /**
     * @param  list<array{worker_id: string, operation: string, parameters: array<string, mixed>}>  $workers
     */
    public function launch(array $workers, string $bootGate): void
    {
        if ($workers === []) {
            throw new RuntimeException('Un scénario doit lancer au moins un worker.');
        }

        $this->startedAt = $this->startedAt === 0.0 ? microtime(true) : $this->startedAt;

        try {
            foreach ($workers as $worker) {
                $workerId = $worker['worker_id'];

                if (isset($this->workers[$workerId])) {
                    throw new RuntimeException('Identifiant de worker dupliqué.');
                }

                $specPath = $this->context->writeWorkerSpec(
                    workerId: $workerId,
                    operation: $worker['operation'],
                    bootGate: $bootGate,
                    parameters: $worker['parameters'],
                    profile: $this->profile,
                );
                $process = new WorkerProcess(
                    context: $this->context,
                    workerId: $workerId,
                    operation: $worker['operation'],
                    specPath: $specPath,
                    timeoutSeconds: $this->profile->processTimeoutSeconds,
                );
                $process->start();
                $this->workers[$workerId] = $process;
            }
        } catch (Throwable $exception) {
            $this->stopAll('launch_failed');

            throw $exception;
        }
    }

    /**
     * @param  list<string>  $participants
     * @return array<string, array<string, int|string|null>>
     */
    public function awaitGate(
        string $gate,
        array $participants,
        ?int $timeoutSeconds = null,
    ): array {
        $timeoutSeconds ??= $this->profile->processTimeoutSeconds;
        $metadata = $this->barrier->waitForParticipants(
            gate: $gate,
            participants: $participants,
            timeoutSeconds: $timeoutSeconds,
            monitor: function (array $arrived) use ($participants): void {
                foreach (array_diff($participants, $arrived) as $workerId) {
                    $worker = $this->workers[$workerId] ?? null;

                    if ($worker instanceof WorkerProcess && $worker->isTerminated()) {
                        throw new RuntimeException(
                            sprintf('Le worker %s s’est terminé avant la barrière attendue.', $workerId),
                        );
                    }
                }
            },
        );

        $this->gateMetadata[$gate] = $metadata;

        return $metadata;
    }

    public function releaseGate(string $gate): void
    {
        $this->barrier->release($gate);
    }

    /**
     * @param  list<string>  $workerIds
     * @return array<string, WorkerResult>
     */
    public function collect(array $workerIds): array
    {
        $globalDeadline = microtime(true) + $this->profile->globalTimeoutSeconds;

        while (true) {
            $active = false;

            foreach ($workerIds as $workerId) {
                if (isset($this->results[$workerId])) {
                    continue;
                }

                $worker = $this->workers[$workerId] ?? null;

                if (! $worker instanceof WorkerProcess) {
                    throw new RuntimeException('Worker inconnu pendant la collecte.');
                }

                if ($worker->poll()) {
                    $active = true;

                    continue;
                }

                $this->results[$workerId] = $worker->collect($this->metadataFor($workerId));
            }

            if (! $active) {
                break;
            }

            if (microtime(true) >= $globalDeadline) {
                foreach ($workerIds as $workerId) {
                    if (isset($this->results[$workerId])) {
                        continue;
                    }

                    $worker = $this->workers[$workerId] ?? null;

                    if ($worker instanceof WorkerProcess) {
                        $this->results[$workerId] = $worker->terminate(
                            'global_timeout',
                            $this->metadataFor($workerId),
                        );
                    }
                }

                break;
            }

            usleep(10_000);
        }

        return array_intersect_key($this->results, array_fill_keys($workerIds, true));
    }

    public function terminate(string $workerId, string $reason): WorkerResult
    {
        $worker = $this->workers[$workerId] ?? null;

        if (! $worker instanceof WorkerProcess) {
            throw new RuntimeException('Worker inconnu pendant la terminaison.');
        }

        return $this->results[$workerId] = $worker->terminate($reason, $this->metadataFor($workerId));
    }

    /**
     * @return array<string, WorkerResult>
     */
    public function results(): array
    {
        return $this->results;
    }

    public function processCount(): int
    {
        return count($this->workers);
    }

    public function elapsedMilliseconds(): float
    {
        return $this->startedAt > 0
            ? max(0, (microtime(true) - $this->startedAt) * 1000)
            : 0;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, bool>  $invariants
     */
    public function report(
        array $metrics,
        array $invariants,
        int $repetition,
    ): void {
        $reportedWorkers = [];

        if ($this->profile->details || in_array(false, $invariants, true)) {
            foreach ($this->results as $result) {
                $reportedWorkers[] = $result->toReport();
            }
        }

        $report = [
            'scenario' => $this->context->scenarioCode,
            'scenario_id' => $this->context->scenarioId,
            'profile' => $this->profile->name,
            'repetition' => $repetition,
            'engine' => $this->engine,
            'server_version' => $this->serverVersion,
            'php_version' => PHP_VERSION,
            'processes_launched' => $this->processCount(),
            'duration_ms' => round($this->elapsedMilliseconds(), 3),
            'metrics' => $metrics,
            'invariants' => $invariants,
        ];

        if ($reportedWorkers !== []) {
            $report['workers'] = $reportedWorkers;
        }

        $prefix = match (true) {
            str_starts_with($this->context->scenarioCode, 'E-') => '[NOTIFICATION-E]',
            str_starts_with($this->context->scenarioCode, 'D-') => '[SQL-TRANSACTION]',
            default => '[SQL-CONCURRENCY]',
        };

        fwrite(
            STDOUT,
            $prefix.' '.json_encode(
                $report,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ).PHP_EOL,
        );
    }

    public function cleanup(): void
    {
        $this->stopAll('scenario_cleanup');
        $this->context->cleanup();
    }

    /**
     * @return array<string, int|string|null>
     */
    private function metadataFor(string $workerId): array
    {
        foreach (array_reverse($this->gateMetadata) as $participants) {
            if (isset($participants[$workerId])) {
                return $participants[$workerId];
            }
        }

        return [];
    }

    private function stopAll(string $reason): void
    {
        $activeWorkers = [];

        foreach ($this->workers as $workerId => $worker) {
            if (isset($this->results[$workerId])) {
                continue;
            }

            try {
                $this->results[$workerId] = $worker->terminate($reason, $this->metadataFor($workerId));
            } catch (Throwable) {
                if ($worker->poll()) {
                    $activeWorkers[] = $workerId;
                }
            }
        }

        if ($activeWorkers !== []) {
            throw new RuntimeException(
                sprintf(
                    'Nettoyage incomplet : des workers restent actifs (%s).',
                    implode(', ', $activeWorkers),
                ),
            );
        }
    }
}
