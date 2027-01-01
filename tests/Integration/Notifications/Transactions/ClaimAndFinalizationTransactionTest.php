<?php

namespace Tests\Integration\Notifications\Transactions;

use Illuminate\Support\Facades\DB;

final class ClaimAndFinalizationTransactionTest extends TransactionTestCase
{
    public function test_d01_two_transactions_race_for_the_same_distribution(): void
    {
        $workerCount = $this->scaleWorkers(2);

        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('D-01');
            $workerIds = $this->workerIds('claim', $workerCount);
            $workers = $this->workerSpecs(
                $workerIds,
                'claim',
                ['distribution_id' => $distributionId, 'race_gate' => 'd01-race'],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d01');
                $orchestrator->awaitGate('d01-race', $workerIds);
                $orchestrator->releaseGate('d01-race');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $workerCount);
                $this->assertWorkersExitedSuccessfully($results);

                $accepted = array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'claimed',
                );
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempts = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->orderBy('attempt_number')
                    ->get();
                $attempt = $attempts->first();
                $tokensMatch = is_string($distribution?->claim_token)
                    && is_string($attempt?->claim_token)
                    && hash_equals($distribution->claim_token, $attempt->claim_token);
                $invariants = [
                    'exactly_one_claim_transaction_won' => count($accepted) === 1,
                    'single_active_attempt_without_duplicate' => $attempts->count() === 1
                        && (int) ($attempt?->attempt_number ?? 0) === 1
                        && ($attempt?->status ?? null) === 'processing'
                        && ($attempt?->result ?? null) === null,
                    'distribution_state_matches_claim' => ($distribution?->status ?? null) === 'processing'
                        && (int) ($distribution?->attempt_count ?? 0) === 1
                        && $tokensMatch,
                    'no_other_transition_was_written' => DB::table('notification_reconciliations')
                        ->where('distribution_id', $distributionId)
                        ->count() === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => $workerCount,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attempts->count(),
                        'accepted_claims' => count($accepted),
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertSame(1, count($accepted));
                $this->assertSame(1, $attempts->count());
                $this->assertSame(1, (int) $distribution?->attempt_count);
                $this->assertSame('processing', $distribution?->status);
                $this->assertSame('processing', $attempt?->status);
                $this->assertNull($attempt?->result);
                $this->assertTrue($tokensMatch);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d02_claim_races_finalization_without_overwriting_state(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('internal');
            $orchestrator = $this->newScenario('D-02');
            $workerIds = ['claim-contender', 'finalizer'];
            $workers = [
                [
                    'worker_id' => $workerIds[0],
                    'operation' => 'claim',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'race_gate' => 'd02-race',
                    ],
                ],
                [
                    'worker_id' => $workerIds[1],
                    'operation' => 'finalize_claim',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'provider_reference' => 'test:d02-finalized',
                        'race_gate' => 'd02-race',
                    ],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d02');
                $orchestrator->awaitGate('d02-race', $workerIds);
                $orchestrator->releaseGate('d02-race');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $distribution = DB::table('notification_distributions')
                    ->where('id', $state['distribution_id'])
                    ->first();
                $attempt = DB::table('notification_attempts')
                    ->where('id', $state['attempt_id'])
                    ->first();
                $attemptsCount = DB::table('notification_attempts')
                    ->where('distribution_id', $state['distribution_id'])
                    ->count();
                $invariants = [
                    'claim_did_not_take_owned_distribution' => $results['claim-contender']->result
                        === 'not_claimed',
                    'finalization_committed_once' => $results['finalizer']->result === 'finalized',
                    'terminal_state_not_overwritten' => ($distribution?->status ?? null) === 'succeeded'
                        && ($distribution?->claim_token ?? null) === null
                        && ($distribution?->processed_at ?? null) !== null,
                    'attempt_history_matches_claim_token' => $attemptsCount === 1
                        && (int) ($attempt?->attempt_number ?? 0) === 1
                        && ($attempt?->status ?? null) === 'completed'
                        && ($attempt?->result ?? null) === 'succeeded'
                        && ($attempt?->provider_reference ?? null) === 'test:d02-finalized'
                        && (int) ($distribution?->attempt_count ?? 0) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => 2,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'claim_result' => $results['claim-contender']->result,
                        'finalizer_result' => $results['finalizer']->result,
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertSame('not_claimed', $results['claim-contender']->result);
                $this->assertSame('finalized', $results['finalizer']->result);
                $this->assertSame('succeeded', $distribution?->status);
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('succeeded', $attempt?->result);
                $this->assertSame('test:d02-finalized', $attempt?->provider_reference);
                $this->assertCount(1, [$attempt]);
                $this->assertSame(1, (int) $distribution?->attempt_count);
                $this->assertNull($distribution?->claim_token);
                $this->assertSame(1, $attemptsCount);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d03_double_finalization_has_a_single_effective_winner(): void
    {
        $workerCount = $this->scaleWorkers(2);

        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $orchestrator = $this->newScenario('D-03');
            $workerIds = $this->workerIds('finalizer', $workerCount);
            $workers = [];

            foreach ($workerIds as $workerId) {
                $workers[] = [
                    'worker_id' => $workerId,
                    'operation' => 'finalize_claim',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'provider_reference' => 'test:d03-'.$workerId,
                        'race_gate' => 'd03-race',
                    ],
                ];
            }

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d03');
                $orchestrator->awaitGate('d03-race', $workerIds);
                $orchestrator->releaseGate('d03-race');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $workerCount);
                $this->assertWorkersExitedSuccessfully($results);

                $finalized = array_values(array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'finalized',
                ));
                $fenced = array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'fenced',
                );
                $winnerReference = $finalized[0]->data['provider_reference'] ?? null;
                $winnerWorker = $finalized[0]->workerId ?? null;
                $distribution = DB::table('notification_distributions')
                    ->where('id', $state['distribution_id'])
                    ->first();
                $attempt = DB::table('notification_attempts')
                    ->where('id', $state['attempt_id'])
                    ->first();
                $attemptsCount = DB::table('notification_attempts')
                    ->where('distribution_id', $state['distribution_id'])
                    ->count();
                $invariants = [
                    'exactly_one_finalization_won' => count($finalized) === 1
                        && count($fenced) === $workerCount - 1,
                    'winner_reference_is_persisted_once' => is_string($winnerReference)
                        && ($attempt?->provider_reference ?? null) === $winnerReference,
                    'no_contradictory_or_overwritten_history' => $attemptsCount === 1
                        && (int) ($attempt?->attempt_number ?? 0) === 1
                        && ($attempt?->status ?? null) === 'completed'
                        && ($attempt?->result ?? null) === 'succeeded'
                        && ($distribution?->status ?? null) === 'succeeded'
                        && (int) ($distribution?->attempt_count ?? 0) === 1
                        && ($distribution?->claim_token ?? null) === null,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => $workerCount,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'finalized_count' => count($finalized),
                        'fenced_count' => count($fenced),
                        'winner_worker' => $winnerWorker,
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertCount(1, $finalized);
                $this->assertCount($workerCount - 1, $fenced);
                $this->assertSame('succeeded', $distribution?->status);
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('succeeded', $attempt?->result);
                $this->assertSame($winnerReference, $attempt?->provider_reference);
                $this->assertSame(1, $attemptsCount);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d04_maintenance_races_finalization_with_one_coherent_transition(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $this->markAttemptStale($state['distribution_id'], $state['attempt_id']);
            $orchestrator = $this->newScenario('D-04');
            $workerIds = ['maintenance-worker', 'finalizer'];
            $workers = [
                [
                    'worker_id' => $workerIds[0],
                    'operation' => 'maintenance',
                    'parameters' => ['limit' => 10, 'race_gate' => 'd04-race'],
                ],
                [
                    'worker_id' => $workerIds[1],
                    'operation' => 'finalize_claim',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'provider_reference' => 'test:d04-finalized',
                        'race_gate' => 'd04-race',
                    ],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d04');
                $orchestrator->awaitGate('d04-race', $workerIds);
                $orchestrator->releaseGate('d04-race');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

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
                $maintenanceReconciled = (int) ($results['maintenance-worker']->data['counts']['reconciled'] ?? -1);
                $finalizerResult = $results['finalizer']->result;
                $finalizeWon = $finalizerResult === 'finalized';
                $maintenanceWon = $maintenanceReconciled === 1;
                $winner = $finalizeWon ? 'finalization' : ($maintenanceWon ? 'maintenance' : 'none');
                $singleTransition = $finalizeWon !== $maintenanceWon;
                $finalizationBranchCoherent = $finalizeWon
                    && ($distribution?->status ?? null) === 'succeeded'
                    && ($attempt?->status ?? null) === 'completed'
                    && ($attempt?->result ?? null) === 'succeeded'
                    && ($attempt?->failure_category ?? null) === null
                    && $reconciliations->count() === 0
                    && $maintenanceReconciled === 0;
                $maintenanceBranchCoherent = $maintenanceWon
                    && ($distribution?->status ?? null) === 'uncertain'
                    && ($attempt?->status ?? null) === 'completed'
                    && ($attempt?->result ?? null) === 'uncertain'
                    && ($attempt?->failure_category ?? null) === 'uncertain'
                    && $reconciliations->count() === 1
                    && ($reconciliation?->before_status ?? null) === 'processing'
                    && ($reconciliation?->after_status ?? null) === 'uncertain'
                    && ($reconciliation?->decision ?? null) === 'unresolved'
                    && $finalizerResult === 'fenced';
                $invariants = [
                    'exactly_one_transition_won' => $singleTransition,
                    'finalized_claim_is_not_overwritten' => ! $finalizeWon || $finalizationBranchCoherent,
                    'maintenance_reconciliation_is_single_and_coherent' => ! $maintenanceWon
                        || $maintenanceBranchCoherent,
                    'counters_history_and_dates_match_winner' => $attemptsCount === 1
                        && (int) ($attempt?->attempt_number ?? 0) === 1
                        && (int) ($distribution?->attempt_count ?? 0) === 1
                        && ($distribution?->claim_token ?? null) === null
                        && ($finalizeWon
                            ? ($distribution?->processed_at ?? null) !== null
                            : ($maintenanceWon
                                ? ($distribution?->processed_at ?? null) === null
                                && ($distribution?->next_attempt_at ?? null) !== null
                                : false)),
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => 2,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'reconciliations' => $reconciliations->count(),
                        'winner' => $winner,
                        'maintenance_reconciled' => $maintenanceReconciled,
                        'finalizer_result' => $finalizerResult,
                        'final_status' => $distribution?->status,
                        'attempt_result' => $attempt?->result,
                    ],
                    $invariants,
                );

                $this->assertTrue($singleTransition);
                $this->assertSame(1, (int) $distribution?->attempt_count);
                $this->assertSame(1, $attemptsCount);
                $this->assertNull($distribution?->claim_token);

                if ($finalizeWon) {
                    $this->assertSame('succeeded', $distribution?->status);
                    $this->assertSame('completed', $attempt?->status);
                    $this->assertSame('succeeded', $attempt?->result);
                    $this->assertSame(0, $reconciliations->count());
                    $this->assertSame(0, $maintenanceReconciled);
                } else {
                    $this->assertSame('uncertain', $distribution?->status);
                    $this->assertSame('completed', $attempt?->status);
                    $this->assertSame('uncertain', $attempt?->result);
                    $this->assertSame(1, $reconciliations->count());
                    $this->assertSame('processing', $reconciliation?->before_status);
                    $this->assertSame('uncertain', $reconciliation?->after_status);
                    $this->assertSame('unresolved', $reconciliation?->decision);
                    $this->assertSame('fenced', $finalizerResult);
                }
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
