<?php

namespace Tests\Integration\Notifications\Transactions;

use Illuminate\Support\Facades\DB;

final class PersistenceRollbackTransactionTest extends TransactionTestCase
{
    public function test_d07_concurrent_unique_inserts_persist_one_row_and_rollback_partial_data(): void
    {
        $workerCount = $this->scaleWorkers(2);

        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $orchestrator = $this->newScenario('D-07');
            $workerIds = $this->workerIds('inserter', $workerCount);
            $sharedProducer = 'd07_probe';
            $sharedHash = hash('sha256', 'd07-shared-'.$orchestrator->context->scenarioId);
            $workers = [];

            foreach ($workerIds as $index => $workerId) {
                $workers[] = [
                    'worker_id' => $workerId,
                    'operation' => 'unique_insert_race',
                    'parameters' => [
                        'shared_producer' => $sharedProducer,
                        'shared_hash' => $sharedHash,
                        'marker_producer' => 'd07_marker_'.($index + 1),
                        'marker_hash' => hash(
                            'sha256',
                            'd07-marker-'.$orchestrator->context->scenarioId.'-'.$workerId,
                        ),
                    ],
                ];
            }

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d07');
                $orchestrator->awaitGate('unique-insert-ready', $workerIds);
                $orchestrator->releaseGate('unique-insert-ready');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $workerCount);
                $this->assertWorkersExitedSuccessfully($results);

                $committed = array_values(array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'committed',
                ));
                $conflicts = array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'conflict',
                );
                $winner = $committed[0] ?? null;
                $winnerMarkerId = $winner?->data['marker_id'] ?? null;
                $winnerTargetId = $winner?->data['target_id'] ?? null;
                $markerIds = [];

                foreach ($results as $result) {
                    $markerId = $result->data['marker_id'] ?? null;

                    if (is_string($markerId)) {
                        $markerIds[] = $markerId;
                    }
                }

                $allConflictsClassified = count($conflicts) === $workerCount - 1;

                foreach ($conflicts as $result) {
                    $error = $result->data['sql_error'] ?? null;
                    $allConflictsClassified = $allConflictsClassified
                        && ($result->data['marker_persisted'] ?? true) === false
                        && ($error['category'] ?? null) === 'unique_constraint_violation'
                        && ($error['sqlstate'] ?? null) === '23000'
                        && ($error['native_code'] ?? null) === 1062
                        && ($error['exception_class'] ?? null) === 'UniqueConstraintViolationException';
                }

                $sharedRows = DB::table('notification_requests')
                    ->where('producer', $sharedProducer)
                    ->where('idempotency_key_hash', $sharedHash)
                    ->get();
                $persistedMarkerIds = DB::table('notification_requests')
                    ->whereIn('id', $markerIds)
                    ->pluck('id')
                    ->all();
                $invariants = [
                    'exactly_one_concurrent_insert_won' => count($committed) === 1
                        && count($conflicts) === $workerCount - 1,
                    'all_losers_received_an_identified_unique_conflict' => $allConflictsClassified,
                    'only_one_target_row_was_persisted' => $sharedRows->count() === 1
                        && ($sharedRows->first()->id ?? null) === $winnerTargetId,
                    'losers_marker_rows_were_rolled_back' => $persistedMarkerIds === [$winnerMarkerId],
                    'no_partial_distribution_or_attempt_was_created' => DB::table('notification_distributions')->count() === 0
                        && DB::table('notification_attempts')->count() === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => $workerCount,
                        'committed_count' => count($committed),
                        'conflict_count' => count($conflicts),
                        'sqlstate' => '23000',
                        'native_code' => 1062,
                        'persisted_shared_rows' => $sharedRows->count(),
                        'persisted_marker_rows' => count($persistedMarkerIds),
                        'persisted_distributions' => DB::table('notification_distributions')->count(),
                        'persisted_attempts' => DB::table('notification_attempts')->count(),
                    ],
                    $invariants,
                );

                $this->assertCount(1, $committed);
                $this->assertCount($workerCount - 1, $conflicts);
                $this->assertSame(1, $sharedRows->count());
                $this->assertSame($winnerTargetId, $sharedRows->first()->id);
                $this->assertSame([$winnerMarkerId], $persistedMarkerIds);
                $this->assertTrue($allConflictsClassified);
                $this->assertSame(0, DB::table('notification_distributions')->count());
                $this->assertSame(0, DB::table('notification_attempts')->count());
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d08_error_after_attempt_insert_rolls_back_the_whole_transaction(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('D-08');
            $workerId = 'sql-failure-after-attempt';
            $workers = $this->workerSpecs(
                [$workerId],
                'claim_then_sql_failure',
                ['distribution_id' => $distributionId],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d08');
                $results = $orchestrator->collect([$workerId]);
                $this->assertIndependentConnections($results, 1);
                $this->assertWorkersExitedSuccessfully($results);

                $result = $results[$workerId];
                $error = $result->data['sql_error'] ?? null;
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attemptsCount = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->count();
                $invariants = [
                    'attempt_was_inserted_before_the_error' => ($result->data['intermediate_attempt_present'] ?? false) === true
                        && ($result->data['intermediate_distribution_status'] ?? null) === 'processing'
                        && (int) ($result->data['intermediate_attempt_count'] ?? 0) === 1,
                    'sql_error_was_classified_by_codes' => ($error['category'] ?? null)
                        === 'sql_error_during_transaction'
                        && ($error['sql_kind'] ?? null) === 'foreign_key_violation'
                        && ($error['sqlstate'] ?? null) === '23000'
                        && ($error['native_code'] ?? null) === 1452,
                    'real_rollback_removed_the_attempt' => $attemptsCount === 0
                        && ($result->data['after_attempts'] ?? -1) === 0
                        && ($result->data['transaction_level'] ?? -1) === 0,
                    'distribution_state_and_counter_were_restored' => ($distribution?->status ?? null) === 'planned'
                        && (int) ($distribution?->attempt_count ?? -1) === 0
                        && ($distribution?->claim_token ?? null) === null
                        && ($distribution?->last_attempt_at ?? null) === null
                        && ($result->data['after_status'] ?? null) === 'planned'
                        && (int) ($result->data['after_attempt_count'] ?? -1) === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'workers' => 1,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'intermediate_attempt_present' => $result->data['intermediate_attempt_present'] ?? null,
                        'after_status' => $result->data['after_status'] ?? null,
                        'after_attempt_count' => $result->data['after_attempt_count'] ?? null,
                        'sqlstate' => $error['sqlstate'] ?? null,
                        'native_code' => $error['native_code'] ?? null,
                        'sql_kind' => $error['sql_kind'] ?? null,
                    ],
                    $invariants,
                );

                $this->assertSame('rolled_back', $result->result);
                $this->assertTrue($result->data['intermediate_attempt_present']);
                $this->assertSqlError(
                    $error,
                    'sql_error_during_transaction',
                    '23000',
                    1452,
                    'foreign_key_violation',
                );
                $this->assertSame('planned', $distribution?->status);
                $this->assertSame(0, (int) $distribution?->attempt_count);
                $this->assertNull($distribution?->claim_token);
                $this->assertNull($distribution?->last_attempt_at);
                $this->assertSame(0, $attemptsCount);
                $this->assertSame(0, $result->data['transaction_level']);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d09_error_during_distribution_update_rolls_back_finalization_completely(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $orchestrator = $this->newScenario('D-09');
            $workerId = 'sql-failure-during-distribution-update';
            $workers = $this->workerSpecs(
                [$workerId],
                'finalize_then_distribution_update_failure',
                ['distribution_id' => $state['distribution_id']],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d09');
                $results = $orchestrator->collect([$workerId]);
                $this->assertIndependentConnections($results, 1);
                $this->assertWorkersExitedSuccessfully($results);

                $result = $results[$workerId];
                $error = $result->data['sql_error'] ?? null;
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
                    'distribution_update_had_succeeded_before_error' => ($result->data['intermediate_distribution_status'] ?? null)
                        === 'succeeded'
                        && ($result->data['intermediate_attempt_status'] ?? null) === 'completed'
                        && ($result->data['intermediate_attempt_result'] ?? null) === 'succeeded',
                    'distribution_update_error_is_classified_by_codes' => ($error['category'] ?? null)
                        === 'sql_error_during_transaction'
                        && ($error['sql_kind'] ?? null) === 'data_too_long'
                        && ($error['sqlstate'] ?? null) === '22001'
                        && ($error['native_code'] ?? null) === 1406,
                    'rollback_restores_distribution_and_claim_ownership' => ($distribution?->status ?? null)
                        === 'processing'
                        && ($distribution?->claim_token ?? null) === $state['claim']->claimToken
                        && ($distribution?->processed_at ?? null) === null
                        && (int) ($distribution?->attempt_count ?? 0) === 1
                        && ($result->data['after_claim_restored'] ?? false) === true,
                    'rollback_restores_attempt_and_removes_false_success' => ($attempt?->status ?? null) === 'processing'
                        && ($attempt?->result ?? null) === null
                        && ($attempt?->provider_reference ?? null) === null
                        && ($attempt?->completed_at ?? null) === null
                        && ($attempt?->execution_started_at ?? null) !== null
                        && $attemptsCount === 1
                        && ($result->data['after_processed_at_present'] ?? true) === false
                        && ($result->data['after_completed_at_present'] ?? true) === false
                        && ($result->data['after_provider_reference_present'] ?? true) === false
                        && ($result->data['transaction_level'] ?? -1) === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'workers' => 1,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'intermediate_distribution_status' => $result->data['intermediate_distribution_status'] ?? null,
                        'final_status' => $distribution?->status,
                        'final_attempt_result' => $attempt?->result,
                        'sqlstate' => $error['sqlstate'] ?? null,
                        'native_code' => $error['native_code'] ?? null,
                        'sql_kind' => $error['sql_kind'] ?? null,
                    ],
                    $invariants,
                );

                $this->assertSame('rolled_back', $result->result);
                $this->assertSame('succeeded', $result->data['intermediate_distribution_status']);
                $this->assertSqlError(
                    $error,
                    'sql_error_during_transaction',
                    '22001',
                    1406,
                    'data_too_long',
                );
                $this->assertSame('processing', $distribution?->status);
                $this->assertSame($state['claim']->claimToken, $distribution?->claim_token);
                $this->assertNull($distribution?->processed_at);
                $this->assertSame('processing', $attempt?->status);
                $this->assertNull($attempt?->result);
                $this->assertNull($attempt?->provider_reference);
                $this->assertNull($attempt?->completed_at);
                $this->assertNotNull($attempt?->execution_started_at);
                $this->assertSame(1, $attemptsCount);
                $this->assertSame(0, $result->data['transaction_level']);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d16_after_real_rollback_a_new_claim_is_persisted_once(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('D-16');
            $workerId = 'rollback-recovery-worker';
            $workers = $this->workerSpecs(
                [$workerId],
                'rollback_then_reclaim',
                ['distribution_id' => $distributionId],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d16');
                $results = $orchestrator->collect([$workerId]);
                $this->assertIndependentConnections($results, 1);
                $this->assertWorkersExitedSuccessfully($results);

                $result = $results[$workerId];
                $error = $result->data['sql_error'] ?? null;
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempt = DB::table('notification_attempts')
                    ->where('id', $result->data['new_attempt_id'] ?? '')
                    ->first();
                $attemptsCount = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->count();
                $oldAttemptPresent = DB::table('notification_attempts')
                    ->where('id', $result->data['old_attempt_id'] ?? '')
                    ->exists();
                $tokensMatch = is_string($distribution?->claim_token)
                    && is_string($attempt?->claim_token)
                    && hash_equals($distribution->claim_token, $attempt->claim_token);
                $invariants = [
                    'failed_transaction_was_really_rolled_back' => ($result->data['after_rollback_status'] ?? null)
                        === 'planned'
                        && (int) ($result->data['after_rollback_attempt_count'] ?? -1) === 0
                        && ($result->data['after_rollback_attempts'] ?? -1) === 0
                        && ($result->data['transaction_level_after_rollback'] ?? -1) === 0,
                    'connection_remained_usable_on_same_session' => ($result->data['connection_same'] ?? false) === true
                        && ($result->data['connection_usable'] ?? false) === true
                        && ($error['category'] ?? null) === 'sql_error_during_transaction',
                    'new_operation_is_persisted_once_without_old_attempt' => $oldAttemptPresent === false
                        && ($result->data['old_attempt_present_after_recovery'] ?? true) === false
                        && ($result->data['new_attempt_present'] ?? false) === true
                        && ($result->data['token_rotated'] ?? false) === true
                        && $attemptsCount === 1
                        && ($attempt?->attempt_number ?? null) === 1
                        && ($attempt?->distribution_id ?? null) === $distributionId,
                    'final_distribution_state_is_coherent' => ($distribution?->status ?? null) === 'processing'
                        && (int) ($distribution?->attempt_count ?? 0) === 1
                        && ($distribution?->claim_token ?? null) !== null
                        && $tokensMatch
                        && ($result->data['final_status'] ?? null) === 'processing'
                        && (int) ($result->data['final_attempt_count'] ?? -1) === 1
                        && ($result->data['final_attempts'] ?? -1) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'workers' => 1,
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsCount,
                        'sqlstate' => $error['sqlstate'] ?? null,
                        'native_code' => $error['native_code'] ?? null,
                        'connection_same' => $result->data['connection_same'] ?? null,
                        'old_attempt_removed' => ! $oldAttemptPresent,
                        'new_attempt_persisted' => $attempt !== null,
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertSame('rolled_back_and_reclaimed', $result->result);
                $this->assertSqlError(
                    $error,
                    'sql_error_during_transaction',
                    '23000',
                    1452,
                    'foreign_key_violation',
                );
                $this->assertSame(0, $result->data['after_rollback_attempts']);
                $this->assertTrue($result->data['connection_same']);
                $this->assertTrue($result->data['connection_usable']);
                $this->assertFalse($oldAttemptPresent);
                $this->assertSame(1, $attemptsCount);
                $this->assertNotNull($attempt);
                $this->assertSame(1, $attempt->attempt_number);
                $this->assertSame('processing', $attempt->status);
                $this->assertTrue($tokensMatch);
                $this->assertSame('processing', $distribution?->status);
                $this->assertSame(1, (int) $distribution?->attempt_count);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
