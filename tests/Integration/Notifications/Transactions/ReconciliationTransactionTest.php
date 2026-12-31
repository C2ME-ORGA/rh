<?php

namespace Tests\Integration\Notifications\Transactions;

use Illuminate\Support\Facades\DB;

final class ReconciliationTransactionTest extends TransactionTestCase
{
    public function test_d05_reconciliation_and_maintenance_produce_one_transition(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $this->markAttemptStale($state['distribution_id'], $state['attempt_id']);
            $orchestrator = $this->newScenario('D-05');
            $workerIds = ['reconciler', 'maintenance-worker'];
            $workers = [
                [
                    'worker_id' => $workerIds[0],
                    'operation' => 'reconcile_stale',
                    'parameters' => ['limit' => 10, 'race_gate' => 'd05-race'],
                ],
                [
                    'worker_id' => $workerIds[1],
                    'operation' => 'maintenance',
                    'parameters' => ['limit' => 10, 'race_gate' => 'd05-race'],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d05');
                $orchestrator->awaitGate('d05-race', $workerIds);
                $orchestrator->releaseGate('d05-race');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $reconcilerCount = (int) ($results['reconciler']->data['reconciled'] ?? -1);
                $maintenanceCount = (int) ($results['maintenance-worker']->data['counts']['reconciled'] ?? -1);
                $totalTransitions = $reconcilerCount + $maintenanceCount;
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
                $invariants = [
                    'exactly_one_reconciliation_transition' => $totalTransitions === 1
                        && $reconciliations->count() === 1,
                    'final_state_is_coherent' => ($distribution?->status ?? null) === 'uncertain'
                        && ($distribution?->claim_token ?? null) === null
                        && ($distribution?->processed_at ?? null) === null
                        && (int) ($distribution?->attempt_count ?? 0) === 1,
                    'attempt_history_is_single_and_unchanged' => $attemptsCount === 1
                        && (int) ($attempt?->attempt_number ?? 0) === 1
                        && ($attempt?->status ?? null) === 'completed'
                        && ($attempt?->result ?? null) === 'uncertain'
                        && ($attempt?->failure_category ?? null) === 'uncertain',
                    'reconciliation_record_matches_attempt' => ($reconciliation?->attempt_id ?? null)
                        === $state['attempt_id']
                        && ($reconciliation?->before_status ?? null) === 'processing'
                        && ($reconciliation?->after_status ?? null) === 'uncertain'
                        && ($reconciliation?->decision ?? null) === 'unresolved'
                        && ($reconciliation?->resolved_at ?? null) === null,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => 2,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'reconciliation_count' => $reconciliations->count(),
                        'reconciler_reconciled' => $reconcilerCount,
                        'maintenance_reconciled' => $maintenanceCount,
                        'final_status' => $distribution?->status,
                        'attempt_result' => $attempt?->result,
                    ],
                    $invariants,
                );

                $this->assertSame(1, $totalTransitions);
                $this->assertCount(1, $reconciliations);
                $this->assertSame('uncertain', $distribution?->status);
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame(1, $attemptsCount);
                $this->assertSame(1, (int) $distribution?->attempt_count);
                $this->assertNull($distribution?->claim_token);
                $this->assertNull($reconciliation?->resolved_at);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d06_double_reconciliation_has_no_contradictory_decision_or_duplicate(): void
    {
        $workerCount = $this->scaleWorkers(2);

        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->createUncertainEmail();
            $orchestrator = $this->newScenario('D-06');
            $workerIds = $this->workerIds('resolver', $workerCount);
            $workers = [];
            $decisionsByWorker = [];

            foreach ($workerIds as $index => $workerId) {
                $decision = $index % 2 === 0 ? 'confirmed_succeeded' : 'confirmed_not_sent_terminal';
                $decisionsByWorker[$workerId] = $decision;
                $workers[] = [
                    'worker_id' => $workerId,
                    'operation' => 'resolve_uncertain',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'race_gate' => 'd06-race',
                        ...$this->resolutionParameters($decision, $workerId),
                    ],
                ];
            }

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d06');
                $orchestrator->awaitGate('d06-race', $workerIds);
                $orchestrator->releaseGate('d06-race');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $workerCount);
                $this->assertWorkersExitedSuccessfully($results);

                $resolved = array_values(array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'resolved',
                ));
                $rejected = array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'rejected',
                );
                $winner = $resolved[0] ?? null;
                $winningDecision = $winner?->data['decision'] ?? null;
                $expectedStatus = match ($winningDecision) {
                    'confirmed_succeeded' => 'succeeded',
                    'confirmed_not_sent_terminal' => 'definitive_failed',
                    default => null,
                };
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
                $losersRejectedCoherently = count($rejected) === $workerCount - 1;

                foreach ($rejected as $result) {
                    $losersRejectedCoherently = $losersRejectedCoherently
                        && ($result->data['rejection_code'] ?? null) === 'distribution_not_pending';
                }

                $invariants = [
                    'exactly_one_decision_was_accepted' => count($resolved) === 1
                        && $losersRejectedCoherently,
                    'no_contradictory_reconciliation_record' => $reconciliations->count() === 1
                        && ($reconciliation?->decision ?? null) === $winningDecision
                        && ($reconciliation?->after_status ?? null) === $expectedStatus
                        && ($reconciliation?->resolved_at ?? null) !== null
                        && ($reconciliation?->attempt_id ?? null) === $state['attempt_id'],
                    'final_distribution_matches_winner' => ($distribution?->status ?? null) === $expectedStatus
                        && ($distribution?->claim_token ?? null) === null,
                    'attempt_history_is_not_overwritten' => $attemptsCount === 1
                        && (int) ($attempt?->attempt_number ?? 0) === 1
                        && ($attempt?->status ?? null) === 'completed'
                        && ($attempt?->result ?? null) === 'uncertain'
                        && (int) ($distribution?->attempt_count ?? 0) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => $workerCount,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'reconciliation_count' => $reconciliations->count(),
                        'accepted_resolutions' => count($resolved),
                        'rejected_resolutions' => count($rejected),
                        'winning_decision' => $winningDecision,
                        'winner_worker' => $winner?->workerId,
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertCount(1, $resolved);
                $this->assertCount($workerCount - 1, $rejected);
                $this->assertCount(1, $reconciliations);
                $this->assertSame($winningDecision, $reconciliation?->decision);
                $this->assertSame($expectedStatus, $reconciliation?->after_status);
                $this->assertSame($expectedStatus, $distribution?->status);
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame($decisionsByWorker[$winner?->workerId] ?? null, $winningDecision);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d13_deadlock_during_reconciliation_rolls_back_then_recovers_without_duplicate(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->createUncertainWithReconciliation();
            $anchors = $this->createAnchorDistributions(4);
            $orchestrator = $this->newScenario('D-13');
            $resolutionWorkerId = 'resolution-deadlocked';
            $blockerWorkerId = 'reconciliation-blocker';
            $recoveryWorkerId = 'recovery-resolution';

            try {
                $orchestrator->launch(
                    [[
                        'worker_id' => $resolutionWorkerId,
                        'operation' => 'resolution_deadlock',
                        'parameters' => [
                            'distribution_id' => $state['distribution_id'],
                            ...$this->resolutionParameters('confirmed_succeeded', $resolutionWorkerId),
                        ],
                    ]],
                    'start-d13-resolution',
                );
                $orchestrator->awaitGate('start-d13-resolution', [$resolutionWorkerId]);
                $orchestrator->releaseGate('start-d13-resolution');
                $distributionLockMetadata = $orchestrator->awaitGate(
                    'resolution-deadlock-distribution-locked',
                    [$resolutionWorkerId],
                );

                $orchestrator->launch(
                    [[
                        'worker_id' => $blockerWorkerId,
                        'operation' => 'reconciliation_lock_blocker',
                        'parameters' => [
                            'distribution_id' => $state['distribution_id'],
                            'reconciliation_id' => $state['reconciliation_id'],
                            'anchor_distribution_ids' => $anchors,
                        ],
                    ]],
                    'start-d13-blocker',
                );
                $orchestrator->awaitGate('start-d13-blocker', [$blockerWorkerId]);
                $orchestrator->releaseGate('start-d13-blocker');
                $reconciliationLockMetadata = $orchestrator->awaitGate(
                    'resolution-deadlock-reconciliation-locked',
                    [$blockerWorkerId],
                );

                $orchestrator->releaseGate('resolution-deadlock-distribution-locked');
                $orchestrator->releaseGate('resolution-deadlock-reconciliation-locked');
                $results = $orchestrator->collect([$resolutionWorkerId, $blockerWorkerId]);
                $this->assertWorkersExitedSuccessfully($results);

                $resolutionResult = $results[$resolutionWorkerId];
                $blockerResult = $results[$blockerWorkerId];
                $deadlockError = $resolutionResult->data['sql_error'] ?? null;

                $orchestrator->launch(
                    [[
                        'worker_id' => $recoveryWorkerId,
                        'operation' => 'resolve_uncertain',
                        'parameters' => [
                            'distribution_id' => $state['distribution_id'],
                            ...$this->resolutionParameters('confirmed_succeeded', $recoveryWorkerId),
                        ],
                    ]],
                    'start-d13-recovery',
                );
                $orchestrator->awaitGate('start-d13-recovery', [$recoveryWorkerId]);
                $orchestrator->releaseGate('start-d13-recovery');
                $recoveryResults = $orchestrator->collect([$recoveryWorkerId]);
                $this->assertWorkersExitedSuccessfully($recoveryResults);
                $allResults = $results + $recoveryResults;
                $this->assertIndependentConnections($allResults, 3);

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
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('id', $state['reconciliation_id'])
                    ->first();
                $invariants = [
                    'engine_reported_real_deadlock_for_resolution' => $resolutionResult->result
                        === 'resolution_deadlock_rolled_back'
                        && ($deadlockError['category'] ?? null) === 'deadlock'
                        && ($deadlockError['sqlstate'] ?? null) === '40001'
                        && ($deadlockError['native_code'] ?? null) === 1213,
                    'resolution_transaction_was_fully_rolled_back' => ($resolutionResult->data['after_distribution_status'] ?? null)
                        === 'uncertain'
                        && (int) ($resolutionResult->data['after_distribution_attempt_count'] ?? -1) === 1
                        && (int) ($resolutionResult->data['after_reconciliation_count'] ?? -1) === 1
                        && ($resolutionResult->data['after_reconciliation_decision'] ?? null) === 'unresolved'
                        && ($resolutionResult->data['after_reconciliation_after_status'] ?? null) === 'uncertain'
                        && ($resolutionResult->data['after_reconciliation_resolved_at_present'] ?? null) === false
                        && (int) ($resolutionResult->data['transaction_level'] ?? -1) === 0,
                    'lock_cycle_used_distribution_and_reconciliation_resources' => ($distributionLockMetadata[$resolutionWorkerId]['locked_distribution_id'] ?? null)
                        === $state['distribution_id']
                        && ($reconciliationLockMetadata[$blockerWorkerId]['locked_reconciliation_id'] ?? null)
                        === $state['reconciliation_id']
                        && $blockerResult->result === 'blocker_committed',
                    'controlled_recovery_reuses_single_reconciliation_record' => $recoveryResults[$recoveryWorkerId]->result
                        === 'resolved'
                        && $reconciliations->count() === 1
                        && ($reconciliation?->decision ?? null) === 'confirmed_succeeded'
                        && ($reconciliation?->after_status ?? null) === 'succeeded'
                        && ($reconciliation?->resolved_at ?? null) !== null
                        && ($reconciliation?->actor_id ?? null) === $recoveryWorkerId,
                    'final_distribution_and_attempt_history_are_coherent' => ($distribution?->status ?? null)
                        === 'succeeded'
                        && ($distribution?->claim_token ?? null) === null
                        && (int) ($distribution?->attempt_count ?? 0) === 1
                        && $attemptsCount === 1
                        && ($attempt?->status ?? null) === 'completed'
                        && ($attempt?->result ?? null) === 'uncertain',
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'workers' => 3,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'reconciliations' => $reconciliations->count(),
                        'victim_worker' => $resolutionWorkerId,
                        'blocker_worker' => $blockerWorkerId,
                        'sqlstate' => $deadlockError['sqlstate'] ?? null,
                        'native_code' => $deadlockError['native_code'] ?? null,
                        'resolution_outcome' => $resolutionResult->result,
                        'blocker_outcome' => $blockerResult->result,
                        'recovery_outcome' => $recoveryResults[$recoveryWorkerId]->result,
                        'final_status' => $distribution?->status,
                        'final_reconciliation_decision' => $reconciliation?->decision,
                    ],
                    $invariants,
                );

                $this->assertSame('resolution_deadlock_rolled_back', $resolutionResult->result);
                $this->assertDeadlockError($deadlockError);
                $this->assertSame('blocker_committed', $blockerResult->result);
                $this->assertSame('resolved', $recoveryResults[$recoveryWorkerId]->result);
                $this->assertSame('uncertain', $resolutionResult->data['after_distribution_status']);
                $this->assertSame('unresolved', $resolutionResult->data['after_reconciliation_decision']);
                $this->assertSame(0, $resolutionResult->data['transaction_level']);
                $this->assertSame('succeeded', $distribution?->status);
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertCount(1, $reconciliations);
                $this->assertSame('confirmed_succeeded', $reconciliation?->decision);
                $this->assertSame('succeeded', $reconciliation?->after_status);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
