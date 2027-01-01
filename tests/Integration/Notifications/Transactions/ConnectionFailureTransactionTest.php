<?php

namespace Tests\Integration\Notifications\Transactions;

use Illuminate\Support\Facades\DB;

final class ConnectionFailureTransactionTest extends TransactionTestCase
{
    public function test_d14_controlled_connection_loss_rolls_back_without_affecting_other_sessions(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $recoveryDistributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('D-14');
            $victimWorkerId = 'connection-victim';
            $witnessWorkerId = 'connection-witness';
            $workers = [
                [
                    'worker_id' => $victimWorkerId,
                    'operation' => 'connection_loss_transaction',
                    'parameters' => [
                        'distribution_id' => $distributionId,
                        'recovery_distribution_id' => $recoveryDistributionId,
                    ],
                ],
                [
                    'worker_id' => $witnessWorkerId,
                    'operation' => 'connection_witness',
                    'parameters' => [],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-d14');
                $victimMetadata = $orchestrator->awaitGate(
                    'connection-loss-transaction-staged',
                    [$victimWorkerId],
                );
                $witnessMetadata = $orchestrator->awaitGate(
                    'connection-witness-ready',
                    [$witnessWorkerId],
                );
                $victimConnectionId = (int) ($victimMetadata[$victimWorkerId]['connection_id'] ?? 0);
                $witnessConnectionId = (int) ($witnessMetadata[$witnessWorkerId]['connection_id'] ?? 0);
                $parentConnectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
                $this->assertGreaterThan(0, $victimConnectionId);
                $this->assertGreaterThan(0, $witnessConnectionId);
                $this->assertGreaterThan(0, $parentConnectionId);
                $this->assertNotSame($victimConnectionId, $witnessConnectionId);
                $this->assertNotSame($victimConnectionId, $parentConnectionId);

                DB::statement('KILL CONNECTION '.$victimConnectionId);
                $parentAfterKill = (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
                $orchestrator->releaseGate('connection-loss-transaction-staged');
                $orchestrator->releaseGate('connection-witness-ready');
                $results = $orchestrator->collect([$victimWorkerId, $witnessWorkerId]);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $victimResult = $results[$victimWorkerId];
                $witnessResult = $results[$witnessWorkerId];
                $connectionError = $victimResult->data['sql_error'] ?? null;
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $recoveryDistribution = DB::table('notification_distributions')
                    ->where('id', $recoveryDistributionId)
                    ->first();
                $parentStillAlive = $parentAfterKill === $parentConnectionId
                    && (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id
                    === $parentConnectionId;
                $invariants = [
                    'only_the_dedicated_victim_connection_was_lost' => $parentStillAlive
                        && ($witnessResult->data['same_connection'] ?? false) === true
                        && ($witnessResult->data['connection_id_before'] ?? null) === $witnessConnectionId
                        && ($witnessResult->data['connection_id_after'] ?? null) === $witnessConnectionId
                        && ($witnessResult->data['connection_usable'] ?? false) === true,
                    'commit_failure_is_classified_as_connection_loss_during_commit' => ($connectionError['category'] ?? null)
                        === 'error_during_commit'
                        && ($connectionError['cause'] ?? null) === 'connection_lost'
                        && ($connectionError['sqlstate'] ?? null) === 'HY000'
                        && in_array($connectionError['native_code'] ?? null, [2006, 2013], true),
                    'uncommitted_update_is_absent_and_commit_outcome_is_explicit' => ($victimResult->data['uncommitted_dispatch_count'] ?? null) === 1
                        && ($victimResult->data['transaction_level_after'] ?? -1) === 0
                        && ($victimResult->data['commit_acknowledged'] ?? true) === false
                        && ($victimResult->data['commit_outcome'] ?? null)
                        === 'server_rolled_back_uncommitted_transaction'
                        && ($victimResult->data['commit_outcome_verified_by_sql'] ?? false) === true
                        && (int) ($distribution?->dispatch_count ?? -1) === 0
                        && ($victimResult->data['original_dispatch_count_after_reconnect'] ?? null) === 0,
                    'connection_is_restored_and_new_operation_is_persisted' => ($victimResult->data['connection_restored'] ?? false) === true
                        && ($victimResult->data['reconnected_connection_id'] ?? 0) > 0
                        && ($victimResult->data['reconnected_connection_id'] ?? 0) !== $victimConnectionId
                        && ($victimResult->data['recovery_applied'] ?? false) === true
                        && ($victimResult->data['database_restored'] ?? false) === true
                        && (int) ($recoveryDistribution?->dispatch_count ?? -1) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'worker_count' => 2,
                        'requests' => 2,
                        'distributions' => 2,
                        'attempts' => 0,
                        'victim_worker' => $victimWorkerId,
                        'witness_worker' => $witnessWorkerId,
                        'sqlstate' => $connectionError['sqlstate'] ?? null,
                        'native_code' => $connectionError['native_code'] ?? null,
                        'cause' => $connectionError['cause'] ?? null,
                        'uncommitted_dispatch_count' => $victimResult->data['uncommitted_dispatch_count'] ?? null,
                        'original_dispatch_count' => (int) ($distribution?->dispatch_count ?? -1),
                        'recovery_dispatch_count' => (int) ($recoveryDistribution?->dispatch_count ?? -1),
                        'commit_acknowledged' => $victimResult->data['commit_acknowledged'] ?? null,
                        'commit_outcome' => $victimResult->data['commit_outcome'] ?? null,
                        'witness_connection_preserved' => $witnessResult->data['same_connection'] ?? null,
                        'parent_connection_preserved' => $parentStillAlive,
                    ],
                    $invariants,
                );

                $this->assertSame('connection_lost_during_commit', $victimResult->result);
                $this->assertSame('connection_alive', $witnessResult->result);
                $this->assertSqlError($connectionError, 'error_during_commit');
                $this->assertSame('connection_lost', $connectionError['cause'] ?? null);
                $this->assertSame('HY000', $connectionError['sqlstate'] ?? null);
                $this->assertContains($connectionError['native_code'] ?? null, [2006, 2013]);
                $this->assertSame(1, $victimResult->data['uncommitted_dispatch_count']);
                $this->assertSame(0, $victimResult->data['transaction_level_after']);
                $this->assertFalse($victimResult->data['commit_acknowledged']);
                $this->assertSame(
                    'server_rolled_back_uncommitted_transaction',
                    $victimResult->data['commit_outcome'],
                );
                $this->assertTrue($victimResult->data['connection_restored']);
                $this->assertTrue($victimResult->data['recovery_applied']);
                $this->assertTrue($victimResult->data['database_restored']);
                $this->assertSame(0, (int) $distribution?->dispatch_count);
                $this->assertSame(1, (int) $recoveryDistribution?->dispatch_count);
                $this->assertTrue($witnessResult->data['same_connection']);
                $this->assertTrue($witnessResult->data['connection_usable']);
                $this->assertTrue($parentStillAlive);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_d15_lock_wait_timeout_rolls_back_then_connection_can_start_new_transaction(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $lockedDistributionId = $this->createPlannedDistribution();
            $anchorDistributionId = $this->createPlannedDistribution();
            $recoveryDistributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('D-15');
            $holderWorkerId = 'lock-holder';
            $victimWorkerId = 'lock-timeout-victim';

            try {
                $orchestrator->launch(
                    [[
                        'worker_id' => $holderWorkerId,
                        'operation' => 'lock_holder',
                        'parameters' => ['distribution_id' => $lockedDistributionId],
                    ]],
                    'start-d15-holder',
                );
                $orchestrator->awaitGate('start-d15-holder', [$holderWorkerId]);
                $orchestrator->releaseGate('start-d15-holder');
                $lockHeldMetadata = $orchestrator->awaitGate('lock-held', [$holderWorkerId]);
                $orchestrator->releaseGate('lock-held');
                $holdMetadata = $orchestrator->awaitGate('hold-until-victim-done', [$holderWorkerId]);

                $orchestrator->launch(
                    [[
                        'worker_id' => $victimWorkerId,
                        'operation' => 'lock_timeout_victim',
                        'parameters' => [
                            'locked_distribution_id' => $lockedDistributionId,
                            'anchor_distribution_id' => $anchorDistributionId,
                            'recovery_distribution_id' => $recoveryDistributionId,
                            'wait_timeout_seconds' => 1,
                        ],
                    ]],
                    'start-d15-victim',
                );
                $orchestrator->awaitGate('start-d15-victim', [$victimWorkerId]);
                $orchestrator->releaseGate('start-d15-victim');
                $victimResults = $orchestrator->collect([$victimWorkerId]);
                $this->assertWorkersExitedSuccessfully($victimResults);
                $orchestrator->releaseGate('hold-until-victim-done');
                $holderResults = $orchestrator->collect([$holderWorkerId]);
                $this->assertWorkersExitedSuccessfully($holderResults);
                $allResults = $victimResults + $holderResults;
                $this->assertIndependentConnections($allResults, 2);

                $victimResult = $victimResults[$victimWorkerId];
                $holderResult = $holderResults[$holderWorkerId];
                $timeoutError = $victimResult->data['sql_error'] ?? null;
                $lockedDistribution = DB::table('notification_distributions')
                    ->where('id', $lockedDistributionId)
                    ->first();
                $anchorDistribution = DB::table('notification_distributions')
                    ->where('id', $anchorDistributionId)
                    ->first();
                $recoveryDistribution = DB::table('notification_distributions')
                    ->where('id', $recoveryDistributionId)
                    ->first();
                $holderLockedBeforeVictim = ($lockHeldMetadata[$holderWorkerId]['locked_distribution_id'] ?? null)
                    === $lockedDistributionId
                    && ($holdMetadata[$holderWorkerId]['locked_distribution_id'] ?? null)
                    === $lockedDistributionId;
                $invariants = [
                    'holder_held_the_lock_during_the_timeout' => $holderLockedBeforeVictim
                        && $holderResult->result === 'lock_released'
                        && (int) ($holderResult->data['transaction_level'] ?? -1) === 0,
                    'engine_returned_lock_wait_timeout_codes' => $victimResult->result === 'lock_wait_timeout'
                        && ($timeoutError['category'] ?? null) === 'lock_wait_timeout'
                        && ($timeoutError['sqlstate'] ?? null) === 'HY000'
                        && ($timeoutError['native_code'] ?? null) === 1205,
                    'victim_transaction_and_anchor_update_were_rolled_back' => (int) ($victimResult->data['transaction_level_after'] ?? -1) === 0
                        && ($victimResult->data['anchor_before'] ?? null) === 0
                        && ($victimResult->data['anchor_after_rollback'] ?? null) === 0
                        && (int) ($anchorDistribution?->dispatch_count ?? -1) === 0
                        && (int) ($lockedDistribution?->dispatch_count ?? -1) === 0
                        && ($lockedDistribution?->status ?? null) === 'planned',
                    'connection_context_restored_and_new_transaction_committed' => ($victimResult->data['connection_same'] ?? false) === true
                        && ($victimResult->data['timeout_restored'] ?? false) === true
                        && ($victimResult->data['new_transaction_succeeded'] ?? false) === true
                        && ($victimResult->data['recovery_before'] ?? null) === 0
                        && ($victimResult->data['recovery_after'] ?? null) === 1
                        && (int) ($recoveryDistribution?->dispatch_count ?? -1) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'workers' => 2,
                        'requests' => 3,
                        'distributions' => 3,
                        'attempts' => 0,
                        'holder_worker' => $holderWorkerId,
                        'victim_worker' => $victimWorkerId,
                        'wait_timeout_seconds' => $victimResult->data['timeout_seconds'] ?? null,
                        'elapsed_ms' => $victimResult->data['elapsed_ms'] ?? null,
                        'sqlstate' => $timeoutError['sqlstate'] ?? null,
                        'native_code' => $timeoutError['native_code'] ?? null,
                        'anchor_before' => $victimResult->data['anchor_before'] ?? null,
                        'anchor_after_rollback' => $victimResult->data['anchor_after_rollback'] ?? null,
                        'recovery_dispatch_count' => (int) ($recoveryDistribution?->dispatch_count ?? -1),
                        'connection_same' => $victimResult->data['connection_same'] ?? null,
                        'timeout_restored' => $victimResult->data['timeout_restored'] ?? null,
                    ],
                    $invariants,
                );

                $this->assertTrue($holderLockedBeforeVictim);
                $this->assertSame('lock_released', $holderResult->result);
                $this->assertSame('lock_wait_timeout', $victimResult->result);
                $this->assertSqlError($timeoutError, 'lock_wait_timeout', 'HY000', 1205, 'lock_wait_timeout');
                $this->assertSame(0, $victimResult->data['transaction_level_after']);
                $this->assertSame(0, $victimResult->data['anchor_after_rollback']);
                $this->assertTrue($victimResult->data['connection_same']);
                $this->assertTrue($victimResult->data['timeout_restored']);
                $this->assertTrue($victimResult->data['new_transaction_succeeded']);
                $this->assertSame('planned', $lockedDistribution?->status);
                $this->assertSame(0, (int) $lockedDistribution?->dispatch_count);
                $this->assertSame(0, (int) $anchorDistribution?->dispatch_count);
                $this->assertSame(1, (int) $recoveryDistribution?->dispatch_count);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
