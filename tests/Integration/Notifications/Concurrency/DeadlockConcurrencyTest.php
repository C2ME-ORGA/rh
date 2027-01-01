<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use Illuminate\Support\Facades\DB;

final class DeadlockConcurrencyTest extends ConcurrencyTestCase
{
    public function test_c11_forced_innodb_deadlock_rolls_back_victim_transaction_completely(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $firstId = $this->createPlannedDistribution();
            $secondId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('C-11');
            $workerIds = ['deadlock-forward', 'deadlock-reverse'];
            $workers = [
                [
                    'worker_id' => $workerIds[0],
                    'operation' => 'deadlock_pair',
                    'parameters' => [
                        'first_distribution_id' => $firstId,
                        'second_distribution_id' => $secondId,
                        'lock_order' => 'forward',
                    ],
                ],
                [
                    'worker_id' => $workerIds[1],
                    'operation' => 'deadlock_pair',
                    'parameters' => [
                        'first_distribution_id' => $firstId,
                        'second_distribution_id' => $secondId,
                        'lock_order' => 'reverse',
                    ],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c11');
                $orchestrator->awaitGate('deadlock-locks-held', $workerIds);
                $orchestrator->releaseGate('deadlock-locks-held');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $outcomes = array_count_values(array_map(
                    static fn ($result): string => $result->result,
                    $results,
                ));
                $rows = DB::table('notification_distributions')
                    ->whereIn('id', [$firstId, $secondId])
                    ->orderBy('id')
                    ->get();
                $bothRowsChangedOnce = $rows->count() === 2
                    && $rows->every(static fn ($row): bool => (int) $row->dispatch_count === 1);
                $totalChanges = (int) $rows->sum('dispatch_count');
                $attemptCount = DB::table('notification_attempts')
                    ->whereIn('distribution_id', [$firstId, $secondId])
                    ->count();
                $invariants = [
                    'innodb_reported_deadlock_error_1213' => ($results['deadlock-forward']->data['sql_state_or_vendor_code'] ?? null)
                        === '1213'
                        || ($results['deadlock-reverse']->data['sql_state_or_vendor_code'] ?? null) === '1213',
                    'one_worker_was_the_deadlock_victim' => ($outcomes['deadlock_victim'] ?? 0) === 1,
                    'the_other_transaction_committed' => ($outcomes['transaction_committed'] ?? 0) === 1,
                    'victim_transaction_updates_were_rolled_back' => $bothRowsChangedOnce
                        && $totalChanges === 2,
                    'no_partial_notification_attempt_was_created' => $attemptCount === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'requests' => 2,
                        'distributions' => 2,
                        'attempts' => $attemptCount,
                        'deadlock_error_code' => $results['deadlock-forward']->data['sql_state_or_vendor_code']
                            ?? $results['deadlock-reverse']->data['sql_state_or_vendor_code']
                            ?? null,
                        'worker_outcomes' => $outcomes,
                        'dispatch_counter_sum' => $totalChanges,
                    ],
                    $invariants,
                );

                $this->assertSame(1, $outcomes['deadlock_victim'] ?? 0);
                $this->assertContains(
                    '1213',
                    [
                        $results['deadlock-forward']->data['sql_state_or_vendor_code'] ?? null,
                        $results['deadlock-reverse']->data['sql_state_or_vendor_code'] ?? null,
                    ],
                );
                $this->assertSame(1, $outcomes['transaction_committed'] ?? 0);
                $this->assertTrue($bothRowsChangedOnce);
                $this->assertSame(2, $totalChanges);
                $this->assertSame(0, $attemptCount);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c12_concurrent_maintenance_lock_race_rolls_back_then_recovers_coherently(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $this->markAttemptStale($state['distribution_id'], $state['attempt_id']);
            $orchestrator = $this->newScenario('C-12');
            $workerIds = ['maintenance-holds-distribution', 'maintenance-holds-attempt'];
            $workers = [
                [
                    'worker_id' => $workerIds[0],
                    'operation' => 'maintenance_lock_race',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'attempt_id' => $state['attempt_id'],
                        'lock_order' => 'distribution',
                    ],
                ],
                [
                    'worker_id' => $workerIds[1],
                    'operation' => 'maintenance_lock_race',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'attempt_id' => $state['attempt_id'],
                        'lock_order' => 'attempt',
                    ],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c12');
                $orchestrator->awaitGate('maintenance-lock-race-locks-held', $workerIds);
                $orchestrator->releaseGate('maintenance-lock-race-locks-held');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $workerOutcomes = array_count_values(array_map(
                    static fn ($result): string => $result->result,
                    $results,
                ));

                $distribution = DB::table('notification_distributions')
                    ->where('id', $state['distribution_id'])
                    ->first();
                $attempt = DB::table('notification_attempts')
                    ->where('id', $state['attempt_id'])
                    ->first();
                $reconciliationCount = DB::table('notification_reconciliations')
                    ->where('distribution_id', $state['distribution_id'])
                    ->count();
                $abortedMaintenance = collect($results)->first(
                    static fn ($result): bool => $result->result === 'maintenance_aborted_during_lock_race',
                );
                $invariants = [
                    'one_maintenance_transaction_aborted_and_rolled_back' => ($workerOutcomes['maintenance_aborted_during_lock_race'] ?? 0) === 1
                        && ($abortedMaintenance?->data['transaction_rolled_back'] ?? false) === true,
                    'other_maintenance_transaction_completed' => ($workerOutcomes['maintained'] ?? 0) === 1,
                    'no_partial_or_duplicate_transition_remains' => $reconciliationCount === 1
                        && $distribution?->status === 'uncertain'
                        && $attempt?->status === 'completed'
                        && $attempt?->result === 'uncertain',
                    'attempt_counter_and_history_are_consistent' => (int) $distribution?->attempt_count === 1
                        && DB::table('notification_attempts')
                            ->where('distribution_id', $state['distribution_id'])
                            ->count() === 1,
                ];

                $orchestrator->report(
                    [
                        ...$this->notificationCounts(),
                        'worker_outcomes' => $workerOutcomes,
                        'final_status' => $distribution?->status,
                        'final_reconciliation_count' => $reconciliationCount,
                        'recovered_after_lock_race' => $distribution?->status === 'uncertain',
                    ],
                    $invariants,
                    $repetition,
                );

                $this->assertSame(1, $workerOutcomes['maintenance_aborted_during_lock_race'] ?? 0);
                $this->assertTrue($abortedMaintenance?->data['transaction_rolled_back'] ?? false);
                $this->assertSame(1, $workerOutcomes['maintained'] ?? 0);
                $this->assertSame(1, $reconciliationCount);
                $this->assertSame(
                    NotificationDistributionStatus::Uncertain->value,
                    $distribution?->status,
                );
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame(1, (int) $distribution?->attempt_count);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
