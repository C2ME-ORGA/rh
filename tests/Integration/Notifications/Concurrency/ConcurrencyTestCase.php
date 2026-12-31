<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Integration\SqlNotificationTestCase;
use Tests\Support\Concurrency\ConcurrencyOrchestrator;
use Tests\Support\Concurrency\ConcurrencyProfile;
use Tests\Support\Concurrency\ScenarioContext;
use Tests\Support\Concurrency\WorkerResult;
use Throwable;

abstract class ConcurrencyTestCase extends SqlNotificationTestCase
{
    protected ConcurrencyProfile $concurrencyProfile;

    /**
     * @var list<ConcurrencyOrchestrator>
     */
    private array $orchestrators = [];

    protected function setUp(): void
    {
        $this->concurrencyProfile = ConcurrencyProfile::fromEnvironment();

        parent::setUp();

        config()->set([
            'queue.default' => 'sync',
            'cache.default' => 'array',
            'mail.default' => 'array',
            'session.driver' => 'array',
            'notifications.reconciliation.stale_after_seconds' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $cleanupFailure = null;

        foreach ($this->orchestrators as $orchestrator) {
            try {
                $orchestrator->cleanup();
            } catch (Throwable $exception) {
                $cleanupFailure ??= $exception;
            }
        }

        $this->orchestrators = [];

        try {
            parent::tearDown();
        } finally {
            if ($cleanupFailure instanceof Throwable) {
                throw $cleanupFailure;
            }
        }
    }

    protected function newScenario(string $scenarioCode): ConcurrencyOrchestrator
    {
        $context = ScenarioContext::create($scenarioCode);
        $orchestrator = new ConcurrencyOrchestrator(
            context: $context,
            profile: $this->concurrencyProfile,
            engine: $this->sqlServerEngine,
            serverVersion: $this->sqlServerRawVersion,
        );
        $this->orchestrators[] = $orchestrator;

        return $orchestrator;
    }

    /**
     * @param  list<array{worker_id: string, operation: string, parameters: array<string, mixed>}>  $workers
     * @return array<string, array<string, int|string|null>>
     */
    protected function startSynchronized(
        ConcurrencyOrchestrator $orchestrator,
        array $workers,
        string $bootGate,
    ): array {
        $orchestrator->launch($workers, $bootGate);
        $workerIds = array_column($workers, 'worker_id');
        $metadata = $orchestrator->awaitGate($bootGate, $workerIds);
        $orchestrator->releaseGate($bootGate);

        return $metadata;
    }

    /**
     * @param  array<string, WorkerResult>  $results
     */
    protected function assertIndependentConnections(array $results, int $expectedProcesses): void
    {
        $processIds = [];
        $connectionIds = [];

        foreach ($results as $result) {
            $this->assertInstanceOf(WorkerResult::class, $result);
            $this->assertNotNull($result->processId, 'Chaque résultat doit identifier son processus PHP.');
            $this->assertNotNull($result->connectionId, 'Chaque processus doit identifier sa session SQL.');
            $processIds[] = $result->processId;
            $connectionIds[] = $result->connectionId;
        }

        $this->assertCount($expectedProcesses, $results);
        $this->assertCount(
            $expectedProcesses,
            array_unique($processIds),
            'Chaque worker doit être un processus PHP indépendant.',
        );
        $this->assertCount(
            $expectedProcesses,
            array_unique($connectionIds),
            'Chaque worker doit posséder une connexion SQL indépendante.',
        );
    }

    /**
     * @param  array<string, WorkerResult>  $results
     */
    protected function assertWorkersExitedSuccessfully(array $results): void
    {
        foreach ($results as $workerId => $result) {
            $this->assertSame(
                0,
                $result->exitCode,
                sprintf('Le worker %s a échoué : %s.', $workerId, json_encode($result->toReport())),
            );
            $this->assertNull(
                $result->errorCode,
                sprintf('Le worker %s a signalé une erreur : %s.', $workerId, json_encode($result->toReport())),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, bool>  $invariants
     */
    protected function reportScenario(
        ConcurrencyOrchestrator $orchestrator,
        int $repetition,
        array $metrics,
        array $invariants,
    ): void {
        $orchestrator->report($metrics, $invariants, $repetition);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createPlannedDistribution(array $overrides = []): string
    {
        $requestId = $this->insertRequest();
        $distributionId = (string) Str::uuid();
        $now = now()->format('Y-m-d H:i:s');

        DB::table('notification_distributions')->insert(array_merge([
            'id' => $distributionId,
            'notification_request_id' => $requestId,
            'channel' => NotificationChannel::Email->value,
            'position' => 0,
            'status' => 'planned',
            'attempt_count' => 0,
            'last_attempt_at' => null,
            'processed_at' => null,
            'next_attempt_at' => null,
            'claim_token' => null,
            'last_dispatched_at' => null,
            'dispatch_count' => 0,
            'dispatch_reserved_until' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));

        return $distributionId;
    }

    /**
     * @return array{distribution_id: string, attempt_id: string, claim: NotificationDistributionClaim}
     */
    protected function claimAndMarkExecution(string $channel = 'email'): array
    {
        $distributionId = $this->createPlannedDistribution(['channel' => $channel]);
        $claim = app(NotificationDistributionClaimer::class)->claim($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            throw new RuntimeException('La distribution de fixture n’a pas été revendiquée.');
        }

        if (! app(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim)) {
            throw new RuntimeException('Le marqueur d’exécution de fixture n’a pas été écrit.');
        }

        return [
            'distribution_id' => $distributionId,
            'attempt_id' => $claim->attemptId,
            'claim' => $claim,
        ];
    }

    /**
     * @return array{distribution_id: string, attempt_id: string}
     */
    protected function createUncertainEmail(): array
    {
        $state = $this->claimAndMarkExecution();

        app(NotificationDistributionFinalizer::class)->markUncertain(
            $state['claim'],
            'test_uncertain',
            'État incertain synthétique pour test de concurrence.',
        );

        return [
            'distribution_id' => $state['distribution_id'],
            'attempt_id' => $state['attempt_id'],
        ];
    }

    protected function markAttemptStale(string $distributionId, string $attemptId): void
    {
        $stale = now()->subMinutes(10);

        DB::table('notification_attempts')
            ->where('id', $attemptId)
            ->update([
                'started_at' => $stale,
                'execution_started_at' => $stale,
                'updated_at' => now(),
            ]);

        DB::table('notification_distributions')
            ->where('id', $distributionId)
            ->update([
                'last_attempt_at' => $stale,
                'updated_at' => now(),
            ]);
    }

    protected function createTechnicalAdmin(): User
    {
        $role = Role::query()->firstOrCreate(
            ['code' => SystemRole::TechnicalAdmin->value],
            [
                'name' => SystemRole::TechnicalAdmin->label(),
                'description' => SystemRole::TechnicalAdmin->description(),
                'is_system' => true,
            ],
        );

        $user = User::factory()->create([
            'email' => 'concurrency-admin-'.Str::uuid().'@example.test',
        ]);
        $user->role_id = (int) $role->getKey();
        $user->save();

        return $user;
    }

    /**
     * @return array{requests: int, distributions: int, attempts: int, reconciliations: int}
     */
    protected function notificationCounts(): array
    {
        return [
            'requests' => DB::table('notification_requests')->count(),
            'distributions' => DB::table('notification_distributions')->count(),
            'attempts' => DB::table('notification_attempts')->count(),
            'reconciliations' => DB::table('notification_reconciliations')->count(),
        ];
    }

    /**
     * @param  list<string>  $workerIds
     * @param  array<string, mixed>  $parameters
     * @return list<array{worker_id: string, operation: string, parameters: array<string, mixed>}>
     */
    protected function workerSpecs(
        array $workerIds,
        string $operation,
        array $parameters,
    ): array {
        return array_map(
            static fn (string $workerId): array => [
                'worker_id' => $workerId,
                'operation' => $operation,
                'parameters' => $parameters,
            ],
            $workerIds,
        );
    }

    protected function finishScenario(ConcurrencyOrchestrator $orchestrator): void
    {
        $orchestrator->cleanup();
        $this->orchestrators = array_values(array_filter(
            $this->orchestrators,
            static fn (ConcurrencyOrchestrator $candidate): bool => $candidate !== $orchestrator,
        ));
    }
}
