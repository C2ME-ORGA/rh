<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationDistribution;
use Illuminate\Support\Facades\DB;

final class StaleClaimConcurrencyTest extends ConcurrencyTestCase
{
    public function test_c09_manual_resolution_and_old_worker_finalization_race_after_stale_invalidation(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution(['channel' => 'email']);
            $actor = $this->createTechnicalAdmin();
            $orchestrator = $this->newScenario('C-09');
            $oldWorkerId = 'old-email-worker';
            $workerSpec = $this->workerSpecs(
                [$oldWorkerId],
                'claim_mark_pause_race',
                [
                    'distribution_id' => $distributionId,
                    'pause_gate' => 'c09-active-worker',
                    'race_gate' => 'c09-finalization-race',
                ],
            );

            try {
                $this->startSynchronized($orchestrator, $workerSpec, 'start-c09-worker');
                $orchestrator->awaitGate('c09-active-worker', [$oldWorkerId]);
                $attemptId = (string) DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->value('id');
                $this->assertNotSame('', $attemptId);
                $this->markAttemptStale($distributionId, $attemptId);

                $maintenanceId = 'invalidation-maintenance';
                $maintenanceSpecs = $this->workerSpecs(
                    [$maintenanceId],
                    'maintenance',
                    ['limit' => 10],
                );
                $orchestrator->launch($maintenanceSpecs, 'start-c09-maintenance');
                $orchestrator->awaitGate('start-c09-maintenance', [$maintenanceId]);
                $orchestrator->releaseGate('start-c09-maintenance');
                $maintenanceResults = $orchestrator->collect([$maintenanceId]);
                $this->assertWorkersExitedSuccessfully($maintenanceResults);

                $invalidated = NotificationDistribution::query()->findOrFail($distributionId);
                $this->assertSame(NotificationDistributionStatus::Uncertain, $invalidated->status);
                $this->assertNull($invalidated->claim_token);

                $resolutionId = 'authorized-resolution';
                $resolutionSpecs = $this->workerSpecs(
                    [$resolutionId],
                    'resolve_uncertain_command',
                    [
                        'distribution_id' => $distributionId,
                        'actor_email' => $actor->email,
                        'race_gate' => 'c09-finalization-race',
                    ],
                );
                $orchestrator->launch($resolutionSpecs, 'start-c09-resolution');
                $orchestrator->awaitGate('start-c09-resolution', [$resolutionId]);
                $orchestrator->releaseGate('start-c09-resolution');
                $orchestrator->releaseGate('c09-active-worker');

                $raceParticipants = [$oldWorkerId, $resolutionId];
                $orchestrator->awaitGate('c09-finalization-race', $raceParticipants);
                $orchestrator->releaseGate('c09-finalization-race');
                $raceResults = $orchestrator->collect($raceParticipants);
                $this->assertWorkersExitedSuccessfully($raceResults);

                $results = $maintenanceResults + $raceResults;
                $this->assertIndependentConnections($results, 3);
                $distribution = NotificationDistribution::query()->findOrFail($distributionId);
                $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('attempt_id', $attemptId)
                    ->first();
                $invariants = [
                    'maintenance_invalidated_the_old_claim' => $invalidated->status
                        === NotificationDistributionStatus::Uncertain
                        && $invalidated->claim_token === null,
                    'authorized_resolution_won_a_consistent_transition' => $raceResults[$resolutionId]->result
                        === 'resolved'
                        && $distribution->status === NotificationDistributionStatus::Succeeded,
                    'old_worker_fencing_rejected_finalization' => $raceResults[$oldWorkerId]->result === 'fenced',
                    'reconciliation_history_is_single_and_auditable' => DB::table('notification_reconciliations')
                        ->where('distribution_id', $distributionId)
                        ->count() === 1
                        && $reconciliation?->before_status === 'processing'
                        && $reconciliation?->after_status === 'succeeded'
                        && $reconciliation?->decision === 'confirmed_succeeded',
                    'attempt_history_and_external_channel_are_unchanged' => $attempt?->status === 'completed'
                        && $attempt?->result === 'uncertain'
                        && DB::table('notifications')->where('id', $attemptId)->count() === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        ...$this->notificationCounts(),
                        'final_status' => $distribution->status->value,
                        'old_worker_result' => $raceResults[$oldWorkerId]->result,
                        'resolution_result' => $raceResults[$resolutionId]->result,
                        'maintenance_reconciled' => $maintenanceResults[$maintenanceId]->data['counts']['reconciled'],
                    ],
                    $invariants,
                );

                $this->assertSame('resolved', $raceResults[$resolutionId]->result);
                $this->assertSame('fenced', $raceResults[$oldWorkerId]->result);
                $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame('confirmed_succeeded', $reconciliation?->decision);
                $this->assertSame(1, DB::table('notification_reconciliations')
                    ->where('distribution_id', $distributionId)
                    ->count());
                $this->assertSame(0, DB::table('notifications')->where('id', $attemptId)->count());
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c13_killed_worker_after_execution_marker_is_reconciled_as_stale(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution(['channel' => 'email']);
            $orchestrator = $this->newScenario('C-13');
            $workerId = 'worker-to-kill';
            $workers = $this->workerSpecs(
                [$workerId],
                'claim_mark_pause',
                [
                    'distribution_id' => $distributionId,
                    'pause_gate' => 'c13-execution-started',
                ],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c13');
                $orchestrator->awaitGate('c13-execution-started', [$workerId]);

                $attempt = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->first();
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $markerPersisted = $attempt?->execution_started_at !== null
                    && $attempt?->status === 'processing'
                    && $distribution?->status === 'processing'
                    && is_string($distribution?->claim_token);
                $attemptId = (string) $attempt?->id;
                $this->assertTrue($markerPersisted);
                $this->assertNotSame('', $attemptId);
                $this->markAttemptStale($distributionId, $attemptId);

                $killed = $orchestrator->terminate($workerId, 'worker_killed_after_execution');

                $maintenanceId = 'stale-worker-maintenance';
                $maintenanceSpecs = $this->workerSpecs(
                    [$maintenanceId],
                    'maintenance',
                    ['limit' => 10],
                );
                $orchestrator->launch($maintenanceSpecs, 'start-c13-maintenance');
                $orchestrator->awaitGate('start-c13-maintenance', [$maintenanceId]);
                $orchestrator->releaseGate('start-c13-maintenance');
                $maintenanceResults = $orchestrator->collect([$maintenanceId]);
                $this->assertWorkersExitedSuccessfully($maintenanceResults);

                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('attempt_id', $attemptId)
                    ->first();
                $results = [$workerId => $killed] + $maintenanceResults;
                $this->assertIndependentConnections($results, 2);
                $invariants = [
                    'execution_started_at_was_persisted_before_termination' => $markerPersisted,
                    'worker_process_was_terminated_nonzero' => $killed->exitCode !== 0
                        && $killed->errorCode === 'worker_killed_after_execution',
                    'claim_remains_traceable_in_attempt_history' => is_string($attempt?->claim_token)
                        && $distribution?->claim_token === null
                        && $attempt?->execution_started_at !== null,
                    'maintenance_identified_and_recorded_stale_email_execution' => $distribution?->status === 'uncertain'
                        && $attempt?->result === 'uncertain'
                        && $reconciliation?->decision === 'unresolved',
                    'there_is_no_false_success_or_duplicate_attempt' => $attempt?->status === 'completed'
                        && DB::table('notification_attempts')
                            ->where('distribution_id', $distributionId)
                            ->count() === 1
                        && DB::table('notifications')->where('id', $attemptId)->count() === 0,
                ];

                $orchestrator->report(
                    [
                        ...$this->notificationCounts(),
                        'final_status' => $distribution?->status,
                        'attempt_result' => $attempt?->result,
                        'worker_exit_code' => $killed->exitCode,
                        'stale_reconciliations' => $maintenanceResults[$maintenanceId]->data['counts']['reconciled'],
                    ],
                    $invariants,
                    $repetition,
                );

                $this->assertNotSame(0, $killed->exitCode);
                $this->assertSame('worker_killed_after_execution', $killed->errorCode);
                $this->assertSame('uncertain', $distribution?->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame('unresolved', $reconciliation?->decision);
                $this->assertSame(1, DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->count());
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c14_paused_old_worker_is_fenced_after_maintenance_invalidates_claim(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution(['channel' => 'email']);
            $orchestrator = $this->newScenario('C-14');
            $workerId = 'paused-old-worker';
            $workers = $this->workerSpecs(
                [$workerId],
                'claim_mark_pause_finalize',
                [
                    'distribution_id' => $distributionId,
                    'pause_gate' => 'c14-worker-paused',
                ],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c14-worker');
                $orchestrator->awaitGate('c14-worker-paused', [$workerId]);
                $attemptId = (string) DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->value('id');
                $this->markAttemptStale($distributionId, $attemptId);

                $maintenanceId = 'claim-invalidation-maintenance';
                $maintenanceSpecs = $this->workerSpecs(
                    [$maintenanceId],
                    'maintenance',
                    ['limit' => 10],
                );
                $orchestrator->launch($maintenanceSpecs, 'start-c14-maintenance');
                $orchestrator->awaitGate('start-c14-maintenance', [$maintenanceId]);
                $orchestrator->releaseGate('start-c14-maintenance');
                $maintenanceResults = $orchestrator->collect([$maintenanceId]);
                $this->assertWorkersExitedSuccessfully($maintenanceResults);
                $invalidated = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $this->assertSame('uncertain', $invalidated?->status);
                $this->assertNull($invalidated?->claim_token);

                $orchestrator->releaseGate('c14-worker-paused');
                $workerResults = $orchestrator->collect([$workerId]);
                $this->assertWorkersExitedSuccessfully($workerResults);
                $results = $maintenanceResults + $workerResults;
                $this->assertIndependentConnections($results, 2);

                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('attempt_id', $attemptId)
                    ->first();
                $invariants = [
                    'maintenance_invalidated_distribution_claim' => $distribution?->status === 'uncertain'
                        && $distribution?->claim_token === null,
                    'resumed_old_worker_write_was_rejected' => $workerResults[$workerId]->result === 'fenced',
                    'attempt_history_was_not_overwritten' => $attempt?->status === 'completed'
                        && $attempt?->result === 'uncertain'
                        && $attempt?->execution_started_at !== null,
                    'one_unresolved_reconciliation_was_kept' => DB::table('notification_reconciliations')
                        ->where('distribution_id', $distributionId)
                        ->count() === 1
                        && $reconciliation?->decision === 'unresolved',
                    'no_external_smtp_claim_is_made' => DB::table('notifications')
                        ->where('id', $attemptId)
                        ->count() === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        ...$this->notificationCounts(),
                        'final_status' => $distribution?->status,
                        'stale_worker_result' => $workerResults[$workerId]->result,
                        'maintenance_reconciled' => $maintenanceResults[$maintenanceId]->data['counts']['reconciled'],
                    ],
                    $invariants,
                );

                $this->assertSame('fenced', $workerResults[$workerId]->result);
                $this->assertSame('uncertain', $distribution?->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame('unresolved', $reconciliation?->decision);
                $this->assertSame(0, DB::table('notifications')->where('id', $attemptId)->count());
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c16_process_local_sql_failure_during_finalization_leaves_recoverable_state(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution(['channel' => 'internal']);
            $orchestrator = $this->newScenario('C-16');
            $workerId = 'sql-failing-worker';
            $workers = $this->workerSpecs(
                [$workerId],
                'finalize_with_process_sql_failure',
                ['distribution_id' => $distributionId],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c16');
                $results = $orchestrator->collect([$workerId]);
                $this->assertIndependentConnections($results, 1);
                $this->assertWorkersExitedSuccessfully($results);

                $worker = $results[$workerId];
                $attemptId = (string) ($worker->data['attempt_id'] ?? '');
                $beforeRecovery = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attemptBeforeRecovery = DB::table('notification_attempts')
                    ->where('id', $attemptId)
                    ->first();
                $noFalseSuccess = $beforeRecovery?->status === 'processing'
                    && $beforeRecovery?->processed_at === null
                    && $attemptBeforeRecovery?->status === 'processing'
                    && $attemptBeforeRecovery?->result === null
                    && $attemptBeforeRecovery?->execution_started_at !== null;

                $this->markAttemptStale($distributionId, $attemptId);
                $maintenanceId = 'sql-recovery-maintenance';
                $maintenanceSpecs = $this->workerSpecs(
                    [$maintenanceId],
                    'maintenance',
                    ['limit' => 10],
                );
                $orchestrator->launch($maintenanceSpecs, 'start-c16-maintenance');
                $orchestrator->awaitGate('start-c16-maintenance', [$maintenanceId]);
                $orchestrator->releaseGate('start-c16-maintenance');
                $maintenanceResults = $orchestrator->collect([$maintenanceId]);
                $this->assertWorkersExitedSuccessfully($maintenanceResults);

                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('attempt_id', $attemptId)
                    ->first();
                $allResults = $results + $maintenanceResults;
                $this->assertIndependentConnections($allResults, 2);
                $invariants = [
                    'finalization_failed_only_inside_the_worker_process' => $worker->result
                        === 'finalization_failed_connection_restored'
                        && ($worker->data['connection_restored'] ?? false) === true,
                    'sql_connection_was_reopened_after_failure' => ($worker->data['engine'] ?? null)
                        === $this->sqlServerEngine
                        && ($worker->data['engine_version'] ?? null)
                        === $this->sqlServerVersion,
                    'no_false_success_or_partial_attempt_update_was_persisted' => $noFalseSuccess,
                    'maintenance_recovered_processing_state' => $distribution?->status === 'retry_pending'
                        && $attempt?->status === 'completed'
                        && $attempt?->result === 'failed',
                    'reconciliation_and_native_delivery_history_are_coherent' => $reconciliation !== null
                        && $reconciliation->after_status === 'retry_pending'
                        && $reconciliation->decision === 'confirmed_not_sent_retry'
                        && DB::table('notifications')->where('id', $attemptId)->count() === 0,
                ];

                $orchestrator->report(
                    [
                        ...$this->notificationCounts(),
                        'finalization_failure' => $worker->result,
                        'connection_restored' => $worker->data['connection_restored'] ?? false,
                        'pre_recovery_status' => $beforeRecovery?->status,
                        'final_status' => $distribution?->status,
                        'attempt_result' => $attempt?->result,
                        'maintenance_reconciled' => $maintenanceResults[$maintenanceId]->data['counts']['reconciled'],
                    ],
                    $invariants,
                    $repetition,
                );

                $this->assertSame('finalization_failed_connection_restored', $worker->result);
                $this->assertTrue($noFalseSuccess);
                $this->assertSame('retry_pending', $distribution?->status);
                $this->assertSame('completed', $attempt?->status);
                $this->assertSame('failed', $attempt?->result);
                $this->assertSame('confirmed_not_sent_retry', $reconciliation?->decision);
                $this->assertSame(0, DB::table('notifications')->where('id', $attemptId)->count());
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
