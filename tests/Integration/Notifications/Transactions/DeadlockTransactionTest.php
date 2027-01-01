<?php

namespace Tests\Integration\Notifications\Transactions;

use Illuminate\Support\Facades\DB;

final class DeadlockTransactionTest extends TransactionTestCase
{
    public function test_d10_controlled_deadlock_is_detected_with_real_rollback(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $firstId = $this->createPlannedDistribution();
            $secondId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('D-10');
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
                $this->startSynchronized($orchestrator, $workers, 'start-d10');
                $lockMetadata = $orchestrator->awaitGate('deadlock-locks-held', $workerIds);
                $orchestrator->releaseGate('deadlock-locks-held');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $outcomes = array_count_values(array_map(
                    static fn ($result): string => $result->result,
                    $results,
                ));
                $victimResult = collect($results)->first(
                    static fn ($result): bool => $result->result === 'deadlock_victim',
                );
                $winnerResult = collect($results)->first(
                    static fn ($result): bool => $result->result === 'transaction_committed',
                );
                $deadlockError = $victimResult?->data['sql_error'] ?? null;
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
                $firstLocksHeld = ($lockMetadata['deadlock-forward']['locked_distribution_id'] ?? null) === $firstId
                    && ($lockMetadata['deadlock-reverse']['locked_distribution_id'] ?? null) === $secondId
                    && ($lockMetadata['deadlock-forward']['connection_id'] ?? null)
                    !== ($lockMetadata['deadlock-reverse']['connection_id'] ?? null);
                $invariants = [
                    'both_transactions_held_their_first_lock' => $firstLocksHeld,
                    'engine_detected_real_deadlock' => ($deadlockError['category'] ?? null) === 'deadlock'
                        && ($deadlockError['sqlstate'] ?? null) === '40001'
                        && ($deadlockError['native_code'] ?? null) === 1213,
                    'one_worker_was_the_victim_and_the_other_committed' => ($outcomes['deadlock_victim'] ?? 0) === 1
                        && ($outcomes['transaction_committed'] ?? 0) === 1,
                    'victim_transaction_was_rolled_back_on_sql_data' => ($victimResult?->data['transaction_rolled_back'] ?? false) === true
                        && $bothRowsChangedOnce
                        && $totalChanges === 2
                        && $attemptCount === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => 2,
                        'requests' => 2,
                        'distributions' => 2,
                        'attempts' => $attemptCount,
                        'victim_worker' => $victimResult?->workerId,
                        'committed_worker' => $winnerResult?->workerId,
                        'sqlstate' => $deadlockError['sqlstate'] ?? null,
                        'native_code' => $deadlockError['native_code'] ?? null,
                        'dispatch_counter_sum' => $totalChanges,
                        'first_lock_holders' => [
                            'deadlock-forward' => $lockMetadata['deadlock-forward']['locked_distribution_id'] ?? null,
                            'deadlock-reverse' => $lockMetadata['deadlock-reverse']['locked_distribution_id'] ?? null,
                        ],
                    ],
                    $invariants,
                );

                $this->assertTrue($firstLocksHeld);
                $this->assertNotNull($victimResult);
                $this->assertNotNull($winnerResult);
                $this->assertSame(1, $outcomes['deadlock_victim'] ?? 0);
                $this->assertSame(1, $outcomes['transaction_committed'] ?? 0);
                $this->assertDeadlockError($deadlockError);
                $this->assertTrue($victimResult->data['transaction_rolled_back']);
                $this->assertTrue($bothRowsChangedOnce);
                $this->assertSame(2, $totalChanges);
                $this->assertSame(0, $attemptCount);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d11_deadlock_during_claim_rolls_back_claim_and_allows_recovery(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $targetId = $this->createPlannedDistribution();
            $recoveryId = $this->createPlannedDistribution();
            $anchors = $this->createAnchorDistributions(4);
            $orchestrator = $this->newScenario('D-11');
            $claimWorkerId = 'claim-deadlocked';
            $blockerWorkerId = 'gap-blocker';

            try {
                $orchestrator->launch(
                    [[
                        'worker_id' => $claimWorkerId,
                        'operation' => 'claim_deadlock',
                        'parameters' => [
                            'role' => 'claim',
                            'distribution_id' => $targetId,
                            'recovery_distribution_id' => $recoveryId,
                        ],
                    ]],
                    'start-d11-claim',
                );
                $orchestrator->awaitGate('start-d11-claim', [$claimWorkerId]);
                $orchestrator->releaseGate('start-d11-claim');
                $claimLockMetadata = $orchestrator->awaitGate(
                    'claim-deadlock-claim-locked',
                    [$claimWorkerId],
                );

                $orchestrator->launch(
                    [[
                        'worker_id' => $blockerWorkerId,
                        'operation' => 'claim_deadlock',
                        'parameters' => [
                            'role' => 'blocker',
                            'distribution_id' => $targetId,
                            'anchor_distribution_ids' => $anchors,
                        ],
                    ]],
                    'start-d11-blocker',
                );
                $orchestrator->awaitGate('start-d11-blocker', [$blockerWorkerId]);
                $orchestrator->releaseGate('start-d11-blocker');
                $blockerLockMetadata = $orchestrator->awaitGate(
                    'claim-deadlock-blocker-locked',
                    [$blockerWorkerId],
                );

                $orchestrator->releaseGate('claim-deadlock-claim-locked');
                $orchestrator->releaseGate('claim-deadlock-blocker-locked');
                $results = $orchestrator->collect([$claimWorkerId, $blockerWorkerId]);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $claimResult = $results[$claimWorkerId];
                $blockerResult = $results[$blockerWorkerId];
                $deadlockError = $claimResult->data['sql_error'] ?? null;
                $target = DB::table('notification_distributions')->where('id', $targetId)->first();
                $recovery = DB::table('notification_distributions')->where('id', $recoveryId)->first();
                $targetAttempts = DB::table('notification_attempts')
                    ->where('distribution_id', $targetId)
                    ->count();
                $recoveryAttempts = DB::table('notification_attempts')
                    ->where('distribution_id', $recoveryId)
                    ->get();
                $recoveryAttempt = $recoveryAttempts->first();
                $anchorRows = DB::table('notification_distributions')
                    ->whereIn('id', $anchors)
                    ->orderBy('id')
                    ->get();
                $anchorsUpdated = $anchorRows->count() === count($anchors)
                    && $anchorRows->every(static fn ($row): bool => (int) $row->dispatch_count === 1);
                $recoveryTokensMatch = is_string($recovery?->claim_token)
                    && is_string($recoveryAttempt?->claim_token)
                    && hash_equals($recovery->claim_token, $recoveryAttempt->claim_token);
                $invariants = [
                    'claim_transaction_was_the_deadlock_victim' => $claimResult->result === 'claim_deadlock_rolled_back'
                        && ($deadlockError['category'] ?? null) === 'deadlock'
                        && ($deadlockError['sqlstate'] ?? null) === '40001'
                        && ($deadlockError['native_code'] ?? null) === 1213
                        && $blockerResult->result === 'blocker_committed',
                    'both_claim_resources_were_locked_before_cycle' => ($claimLockMetadata[$claimWorkerId]['locked_distribution_id'] ?? null)
                        === $targetId
                        && ($blockerLockMetadata[$blockerWorkerId]['gap_locked_distribution_id'] ?? null)
                        === $targetId,
                    'claim_rollback_left_no_partial_claim_or_attempt' => ($claimResult->data['after_status'] ?? null)
                        === 'planned'
                        && (int) ($claimResult->data['after_attempt_count'] ?? -1) === 0
                        && ($claimResult->data['after_claim_token_present'] ?? true) === false
                        && ($claimResult->data['after_attempts'] ?? -1) === 0
                        && (int) ($claimResult->data['transaction_level'] ?? -1) === 0
                        && ($target?->status ?? null) === 'planned'
                        && (int) ($target?->attempt_count ?? 0) === 0
                        && ($target?->claim_token ?? null) === null
                        && $targetAttempts === 0,
                    'new_claim_after_rollback_persisted_once' => ($claimResult->data['recovery_claimed'] ?? false) === true
                        && $recoveryAttempts->count() === 1
                        && ($recovery?->status ?? null) === 'processing'
                        && (int) ($recovery?->attempt_count ?? 0) === 1
                        && ($recoveryAttempt?->attempt_number ?? null) === 1
                        && ($recoveryAttempt?->id ?? null) === ($claimResult->data['recovery_attempt_id'] ?? null)
                        && $recoveryTokensMatch,
                    'surviving_blocker_persisted_its_work' => $anchorsUpdated,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => 2,
                        'requests' => 6,
                        'distributions' => 6,
                        'attempts' => $recoveryAttempts->count(),
                        'victim_worker' => $claimWorkerId,
                        'blocker_worker' => $blockerWorkerId,
                        'sqlstate' => $deadlockError['sqlstate'] ?? null,
                        'native_code' => $deadlockError['native_code'] ?? null,
                        'claim_outcome' => $claimResult->result,
                        'blocker_outcome' => $blockerResult->result,
                        'target_status' => $target?->status,
                        'target_attempts' => $targetAttempts,
                        'recovery_status' => $recovery?->status,
                        'recovery_attempts' => $recoveryAttempts->count(),
                    ],
                    $invariants,
                );

                $this->assertSame('claim_deadlock_rolled_back', $claimResult->result);
                $this->assertDeadlockError($deadlockError);
                $this->assertSame('blocker_committed', $blockerResult->result);
                $this->assertSame('planned', $target?->status);
                $this->assertSame(0, (int) $target?->attempt_count);
                $this->assertNull($target?->claim_token);
                $this->assertSame(0, $targetAttempts);
                $this->assertSame('processing', $recovery?->status);
                $this->assertSame(1, $recoveryAttempts->count());
                $this->assertTrue($recoveryTokensMatch);
                $this->assertTrue($anchorsUpdated);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d12_deadlock_during_maintenance_rolls_back_then_recovers(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $this->markAttemptStale($state['distribution_id'], $state['attempt_id']);
            $orchestrator = $this->newScenario('D-12');
            $workerIds = ['maintenance-distribution-first', 'maintenance-attempt-first'];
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
                $this->startSynchronized($orchestrator, $workers, 'start-d12');
                $lockMetadata = $orchestrator->awaitGate('maintenance-lock-race-locks-held', $workerIds);
                $orchestrator->releaseGate('maintenance-lock-race-locks-held');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $aborted = array_values(array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'maintenance_aborted_during_lock_race',
                ));
                $maintained = array_values(array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'maintained',
                ));
                $abortedResult = $aborted[0] ?? null;
                $maintainedResult = $maintained[0] ?? null;
                $deadlockError = $abortedResult?->data['sql_error'] ?? null;
                $maintainedReconciled = (int) ($maintainedResult?->data['counts']['reconciled'] ?? -1);
                $distribution = DB::table('notification_distributions')
                    ->where('id', $state['distribution_id'])
                    ->first();
                $attempt = DB::table('notification_attempts')
                    ->where('id', $state['attempt_id'])
                    ->first();
                $attemptsCount = DB::table('notification_attempts')
                    ->where('distribution_id', $state['distribution_id'])
                    ->count();
                $reconciliations = DB::table('notification_reconciliations')
                    ->where('distribution_id', $state['distribution_id'])
                    ->get();
                $reconciliation = $reconciliations->first();
                $cycleHeldBothResources = ($lockMetadata['maintenance-distribution-first']['locked_resource'] ?? null) === 'distribution'
                    && ($lockMetadata['maintenance-distribution-first']['locked_id'] ?? null) === $state['distribution_id']
                    && ($lockMetadata['maintenance-attempt-first']['locked_resource'] ?? null) === 'attempt'
                    && ($lockMetadata['maintenance-attempt-first']['locked_id'] ?? null) === $state['attempt_id'];

                $recoveryState = $this->claimAndMarkExecution('email');
                $this->markAttemptStale($recoveryState['distribution_id'], $recoveryState['attempt_id']);
                $recoveryWorkerId = 'maintenance-recovery';
                $orchestrator->launch(
                    $this->workerSpecs([$recoveryWorkerId], 'maintenance', ['limit' => 10]),
                    'start-d12-recovery',
                );
                $orchestrator->awaitGate('start-d12-recovery', [$recoveryWorkerId]);
                $orchestrator->releaseGate('start-d12-recovery');
                $recoveryResults = $orchestrator->collect([$recoveryWorkerId]);
                $this->assertWorkersExitedSuccessfully($recoveryResults);
                $allResults = $results + $recoveryResults;
                $this->assertIndependentConnections($allResults, 3);

                $recoveryDistribution = DB::table('notification_distributions')
                    ->where('id', $recoveryState['distribution_id'])
                    ->first();
                $recoveryAttempt = DB::table('notification_attempts')
                    ->where('id', $recoveryState['attempt_id'])
                    ->first();
                $recoveryReconciliations = DB::table('notification_reconciliations')
                    ->where('distribution_id', $recoveryState['distribution_id'])
                    ->get();
                $recoveryReconciled = (int) ($recoveryResults[$recoveryWorkerId]->data['counts']['reconciled'] ?? -1);
                $invariants = [
                    'maintenance_deadlock_error_captured_from_engine' => count($aborted) === 1
                        && count($maintained) === 1
                        && ($deadlockError['category'] ?? null) === 'deadlock'
                        && ($deadlockError['sqlstate'] ?? null) === '40001'
                        && ($deadlockError['native_code'] ?? null) === 1213,
                    'victim_maintenance_transaction_rolled_back_cleanly' => ($abortedResult?->data['transaction_rolled_back'] ?? false) === true
                        && (int) ($abortedResult?->data['transaction_level_after'] ?? -1) === 0
                        && ($abortedResult?->data['connection_usable_after'] ?? false) === true
                        && $cycleHeldBothResources,
                    'one_coherent_reconciliation_was_persisted' => $maintainedReconciled === 1
                        && $reconciliations->count() === 1
                        && ($distribution?->status ?? null) === 'uncertain'
                        && ($distribution?->claim_token ?? null) === null
                        && ($attempt?->status ?? null) === 'completed'
                        && ($attempt?->result ?? null) === 'uncertain'
                        && ($reconciliation?->before_status ?? null) === 'processing'
                        && ($reconciliation?->after_status ?? null) === 'uncertain'
                        && ($reconciliation?->decision ?? null) === 'unresolved',
                    'maintenance_recovers_new_stale_work_after_deadlock' => $recoveryReconciled === 1
                        && $recoveryReconciliations->count() === 1
                        && ($recoveryDistribution?->status ?? null) === 'uncertain'
                        && ($recoveryAttempt?->status ?? null) === 'completed'
                        && ($recoveryAttempt?->result ?? null) === 'uncertain'
                        && $attemptsCount === 1
                        && (int) ($distribution?->attempt_count ?? 0) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'workers' => 3,
                        'requests' => 2,
                        'distributions' => 2,
                        'attempts' => $attemptsCount,
                        'reconciliations' => $reconciliations->count() + $recoveryReconciliations->count(),
                        'victim_worker' => $abortedResult?->workerId,
                        'maintained_worker' => $maintainedResult?->workerId,
                        'sqlstate' => $deadlockError['sqlstate'] ?? null,
                        'native_code' => $deadlockError['native_code'] ?? null,
                        'maintenance_reconciled' => $maintainedReconciled,
                        'recovery_reconciled' => $recoveryReconciled,
                        'final_status' => $distribution?->status,
                        'recovery_status' => $recoveryDistribution?->status,
                    ],
                    $invariants,
                );

                $this->assertCount(1, $aborted);
                $this->assertCount(1, $maintained);
                $this->assertNotNull($abortedResult);
                $this->assertNotNull($maintainedResult);
                $this->assertDeadlockError($deadlockError);
                $this->assertTrue($abortedResult->data['transaction_rolled_back']);
                $this->assertSame(0, $abortedResult->data['transaction_level_after']);
                $this->assertTrue($abortedResult->data['connection_usable_after']);
                $this->assertTrue($cycleHeldBothResources);
                $this->assertSame('uncertain', $distribution?->status);
                $this->assertSame(1, $reconciliations->count());
                $this->assertSame('unresolved', $reconciliation?->decision);
                $this->assertSame(1, $recoveryReconciled);
                $this->assertSame('uncertain', $recoveryDistribution?->status);
                $this->assertCount(1, $recoveryReconciliations);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
