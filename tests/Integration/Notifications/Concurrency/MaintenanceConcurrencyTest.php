<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use Illuminate\Support\Facades\DB;

final class MaintenanceConcurrencyTest extends ConcurrencyTestCase
{
    public function test_c06_active_worker_is_fenced_when_maintenance_reconciles_its_stale_claim(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution(['channel' => 'internal']);
            $orchestrator = $this->newScenario('C-06');
            $workerId = 'active-worker';
            $workerSpecs = $this->workerSpecs(
                [$workerId],
                'claim_pause_then_guard',
                [
                    'distribution_id' => $distributionId,
                    'pause_gate' => 'c06-claim-held',
                ],
            );

            try {
                $this->startSynchronized($orchestrator, $workerSpecs, 'start-c06-worker');
                $orchestrator->awaitGate('c06-claim-held', [$workerId]);

                $attemptId = (string) DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->value('id');
                $this->assertNotSame('', $attemptId);

                DB::table('notification_attempts')
                    ->where('id', $attemptId)
                    ->update(['started_at' => now()->subMinutes(10)]);
                DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->update(['last_attempt_at' => now()->subMinutes(10)]);

                $maintenanceId = 'maintenance-worker';
                $maintenanceSpecs = $this->workerSpecs(
                    [$maintenanceId],
                    'maintenance',
                    ['limit' => 10],
                );
                $orchestrator->launch($maintenanceSpecs, 'start-c06-maintenance');
                $orchestrator->awaitGate('start-c06-maintenance', [$maintenanceId]);
                $orchestrator->releaseGate('start-c06-maintenance');
                $maintenanceResults = $orchestrator->collect([$maintenanceId]);
                $this->assertWorkersExitedSuccessfully($maintenanceResults);

                $orchestrator->releaseGate('c06-claim-held');
                $workerResults = $orchestrator->collect([$workerId]);
                $this->assertWorkersExitedSuccessfully($workerResults);
                $results = $maintenanceResults + $workerResults;
                $this->assertIndependentConnections($results, 2);

                $distribution = NotificationDistribution::query()->findOrFail($distributionId);
                $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('attempt_id', $attemptId)
                    ->first();
                $workerRejected = ($workerResults[$workerId]->data['execution_started'] ?? true) === false;
                $invariants = [
                    'maintenance_reconciled_once' => $maintenanceResults[$maintenanceId]->data['counts']['reconciled'] === 1,
                    'old_worker_execution_guard_rejected' => $workerRejected,
                    'attempt_history_is_single_and_completed' => DB::table('notification_attempts')
                        ->where('distribution_id', $distributionId)
                        ->count() === 1
                        && $attempt?->status === 'completed',
                    'reconciliation_matches_recovered_state' => $reconciliation !== null
                        && $reconciliation->before_status === 'processing'
                        && $reconciliation->after_status === 'retry_pending',
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => 1,
                        'reconciliations' => DB::table('notification_reconciliations')->count(),
                        'final_status' => $distribution->status->value,
                        'maintenance_reconciled' => $maintenanceResults[$maintenanceId]->data['counts']['reconciled'],
                        'old_worker_execution_started' => $workerResults[$workerId]->data['execution_started'] ?? null,
                    ],
                    $invariants,
                );

                $this->assertTrue($workerRejected);
                $this->assertSame(NotificationAttemptStatus::Completed->value, $attempt?->status);
                $this->assertSame(NotificationAttemptResult::Failed->value, $attempt?->result);
                $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
                $this->assertSame(NotificationReconciliationDecision::ConfirmedNotSentRetry->value, $reconciliation?->decision);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c07_two_maintenance_processes_reconcile_one_stale_distribution_once(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->claimAndMarkExecution('email');
            $distributionId = $state['distribution_id'];
            $attemptId = $state['attempt_id'];
            $this->markAttemptStale($distributionId, $attemptId);
            $orchestrator = $this->newScenario('C-07');
            $workerIds = ['maintenance-a', 'maintenance-b'];
            $workers = $this->workerSpecs($workerIds, 'maintenance', ['limit' => 10]);

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c07');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $distribution = NotificationDistribution::query()->findOrFail($distributionId);
                $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
                $reconciliations = DB::table('notification_reconciliations')
                    ->where('distribution_id', $distributionId)
                    ->get();
                $reconciled = array_sum(array_map(
                    static fn ($result): int => (int) ($result->data['counts']['reconciled'] ?? 0),
                    $results,
                ));
                $invariants = [
                    'exactly_one_reconciliation_transition' => $reconciled === 1
                        && $reconciliations->count() === 1,
                    'one_completed_uncertain_attempt' => DB::table('notification_attempts')
                        ->where('distribution_id', $distributionId)
                        ->count() === 1
                        && $attempt?->status === 'completed'
                        && $attempt?->result === 'uncertain',
                    'distribution_state_is_uncertain' => $distribution->status
                        === NotificationDistributionStatus::Uncertain,
                    'attempt_number_and_counter_remain_one' => (int) $distribution->attempt_count === 1
                        && (int) $attempt?->attempt_number === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => 1,
                        'reconciliations' => $reconciliations->count(),
                        'maintenance_reconciled_sum' => $reconciled,
                        'final_status' => $distribution->status->value,
                    ],
                    $invariants,
                );

                $this->assertSame(1, $reconciled);
                $this->assertSame(1, $reconciliations->count());
                $this->assertSame(NotificationDistributionStatus::Uncertain, $distribution->status);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame(1, (int) $distribution->attempt_count);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c08_authorized_resolution_races_maintenance_without_a_contradictory_transition(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $state = $this->createUncertainEmail();
            $actor = $this->createTechnicalAdmin();
            $orchestrator = $this->newScenario('C-08');
            $workerIds = ['manual-resolution', 'maintenance-worker'];
            $workers = [
                [
                    'worker_id' => $workerIds[0],
                    'operation' => 'resolve_uncertain_command',
                    'parameters' => [
                        'distribution_id' => $state['distribution_id'],
                        'actor_email' => $actor->email,
                    ],
                ],
                [
                    'worker_id' => $workerIds[1],
                    'operation' => 'maintenance',
                    'parameters' => ['limit' => 10],
                ],
            ];

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c08');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $distribution = NotificationDistribution::query()->findOrFail($state['distribution_id']);
                $attempt = DB::table('notification_attempts')->where('id', $state['attempt_id'])->first();
                $reconciliation = DB::table('notification_reconciliations')
                    ->where('attempt_id', $state['attempt_id'])
                    ->first();
                $distributionReconciliationCount = DB::table('notification_reconciliations')
                    ->where('distribution_id', $state['distribution_id'])
                    ->count();
                $counts = $this->notificationCounts();
                $invariants = [
                    'authorized_manual_resolution_succeeded' => $results['manual-resolution']->result === 'resolved',
                    'maintenance_did_not_reverse_resolution' => $distribution->status
                        === NotificationDistributionStatus::Succeeded,
                    'one_auditable_reconciliation_exists' => $distributionReconciliationCount === 1
                        && $reconciliation?->decision === 'confirmed_succeeded'
                        && $reconciliation?->after_status === 'succeeded',
                    'attempt_history_remains_uncertain' => $attempt?->status === 'completed'
                        && $attempt?->result === 'uncertain',
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        ...$counts,
                        'final_status' => $distribution->status->value,
                        'resolution_command_exit_code' => $results['manual-resolution']->data['command_exit_code'] ?? null,
                        'maintenance_reconciled' => $results['maintenance-worker']->data['counts']['reconciled'] ?? null,
                    ],
                    $invariants,
                );

                $this->assertSame('resolved', $results['manual-resolution']->result);
                $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
                $this->assertSame('confirmed_succeeded', $reconciliation?->decision);
                $this->assertSame('uncertain', $attempt?->result);
                $this->assertSame(1, $distributionReconciliationCount);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
