<?php

namespace Tests\Integration\Notifications\Transactions;

use App\Shared\Notifications\Services\NotificationMaintenanceService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Integration\Notifications\Concurrency\ConcurrencyTestCase;

abstract class TransactionTestCase extends ConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $tables = [
            'notifications',
            'notification_requests',
            'notification_distributions',
            'notification_attempts',
            'notification_reconciliations',
        ];
        $engines = DB::table('information_schema.tables')
            ->where('table_schema', DB::connection()->getDatabaseName())
            ->whereIn('table_name', $tables)
            ->selectRaw('engine AS storage_engine, table_name AS table_identifier')
            ->pluck('storage_engine', 'table_identifier');

        foreach ($tables as $table) {
            $this->assertSame(
                'innodb',
                strtolower((string) ($engines[$table] ?? '')),
                sprintf('La table %s doit utiliser InnoDB pour les tests transactionnels.', $table),
            );
        }
    }

    protected function scaleWorkers(int $baseline): int
    {
        return $this->concurrencyProfile->name === 'stress'
            ? max($baseline, $this->concurrencyProfile->workers)
            : $baseline;
    }

    /**
     * @return list<string>
     */
    protected function workerIds(string $prefix, int $count): array
    {
        return array_map(
            static fn (int $number): string => sprintf('%s-%02d', $prefix, $number),
            range(1, $count),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolutionParameters(string $decision, string $actorId): array
    {
        $parameters = [
            'decision' => $decision,
            'actor_type' => 'concurrency_test',
            'actor_id' => $actorId,
            'justification' => 'Transaction test : décision synthétique contrôlée.',
            'evidence_reference' => 'test:synthetic-evidence',
        ];

        if ($decision !== 'confirmed_succeeded') {
            $parameters['worker_quiescence_reference'] = 'test:synthetic-quiescence';
            $parameters['worker_quiescence_confirmed_at'] = '2026-01-01T00:00:00+00:00';
        }

        return $parameters;
    }

    /**
     * @return array{distribution_id: string, attempt_id: string, reconciliation_id: string}
     */
    protected function createUncertainWithReconciliation(): array
    {
        $state = $this->claimAndMarkExecution('email');
        $this->markAttemptStale($state['distribution_id'], $state['attempt_id']);
        $counts = app(NotificationMaintenanceService::class)->run(10);
        $reconciliation = DB::table('notification_reconciliations')
            ->where('attempt_id', $state['attempt_id'])
            ->first();

        if (
            $counts['reconciled'] !== 1
            || ! is_object($reconciliation)
            || ($reconciliation->decision ?? null) !== 'unresolved'
        ) {
            throw new RuntimeException('La fixture de réconciliation incertaine n’a pas été créée.');
        }

        return [
            'distribution_id' => $state['distribution_id'],
            'attempt_id' => $state['attempt_id'],
            'reconciliation_id' => (string) $reconciliation->id,
        ];
    }

    /**
     * @return list<string>
     */
    protected function createAnchorDistributions(int $count): array
    {
        $ids = [];

        for ($index = 1; $index <= $count; $index++) {
            $ids[] = $this->createPlannedDistribution();
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>|null  $error
     */
    protected function assertSqlError(
        ?array $error,
        string $category,
        ?string $sqlstate = null,
        ?int $nativeCode = null,
        ?string $sqlKind = null,
    ): void {
        $this->assertIsArray($error);
        $this->assertSame($category, $error['category'] ?? null);
        $this->assertNotSame('', (string) ($error['message'] ?? ''));
        $this->assertNotSame('', (string) ($error['source'] ?? ''));

        if ($sqlstate !== null) {
            $this->assertSame($sqlstate, $error['sqlstate'] ?? null);
        }

        if ($nativeCode !== null) {
            $this->assertSame($nativeCode, $error['native_code'] ?? null);
        }

        if ($sqlKind !== null) {
            $this->assertSame($sqlKind, $error['sql_kind'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>|null  $error
     */
    protected function assertDeadlockError(?array $error): void
    {
        $this->assertSqlError(
            $error,
            'deadlock',
            '40001',
            1213,
            'deadlock',
        );
        $this->assertSame('deadlock', $error['cause'] ?? null);
    }
}
