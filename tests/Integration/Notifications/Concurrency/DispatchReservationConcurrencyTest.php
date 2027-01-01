<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;

final class DispatchReservationConcurrencyTest extends ConcurrencyTestCase
{
    public function test_c10_expired_dispatch_reservation_is_reclaimed_once_by_many_publishers(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution([
                'dispatch_count' => 1,
                'last_dispatched_at' => now()->subMinutes(10),
                'dispatch_reserved_until' => now()->subMinutes(5),
            ]);
            $workerIds = array_map(
                static fn (int $worker): string => sprintf('publisher-%02d', $worker),
                range(1, $this->concurrencyProfile->workers),
            );
            $orchestrator = $this->newScenario('C-10');
            $workers = $this->workerSpecs($workerIds, 'dispatch_due', ['limit' => 10]);

            try {
                foreach ($workers as &$worker) {
                    $worker['parameters']['distribution_id'] = $distributionId;
                }
                unset($worker);

                $this->startSynchronized($orchestrator, $workers, 'start-c10');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, count($workerIds));
                $this->assertWorkersExitedSuccessfully($results);

                $dispatchCount = array_sum(array_map(
                    static fn ($result): int => (int) ($result->data['dispatched'] ?? 0),
                    $results,
                ));
                $publishedJobs = array_sum(array_map(
                    static fn ($result): int => (int) ($result->data['published_jobs'] ?? 0),
                    $results,
                ));
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $now = now()->getTimestamp();
                $reservedUntil = $distribution?->dispatch_reserved_until === null
                    ? null
                    : strtotime((string) $distribution->dispatch_reserved_until);
                $reservationIsActive = is_int($reservedUntil) && $reservedUntil > $now;
                $invariants = [
                    'only_one_expired_reservation_was_reclaimed' => $dispatchCount === 1,
                    'only_one_job_was_published' => $publishedJobs === 1,
                    'dispatch_counter_incremented_once' => (int) $distribution?->dispatch_count === 2,
                    'one_active_reservation_remains' => $reservationIsActive,
                    'no_claim_or_attempt_was_created_by_publication' => $distribution?->claim_token === null
                        && (int) $distribution?->attempt_count === 0
                        && DB::table('notification_attempts')
                            ->where('distribution_id', $distributionId)
                            ->count() === 0,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => 0,
                        'processes' => count($workerIds),
                        'effective_dispatches' => $dispatchCount,
                        'published_jobs' => $publishedJobs,
                        'dispatch_count' => (int) $distribution?->dispatch_count,
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertSame(1, $dispatchCount);
                $this->assertSame(1, $publishedJobs);
                $this->assertSame(2, (int) $distribution?->dispatch_count);
                $this->assertTrue($reservationIsActive);
                $this->assertNull($distribution?->claim_token);
                $this->assertSame(0, (int) $distribution?->attempt_count);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c15_interrupted_publication_keeps_reservation_and_is_recovered_by_scheduler(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('C-15');
            $workerId = 'publisher-interrupted';
            $workers = $this->workerSpecs(
                [$workerId],
                'reserve_pause_publication',
                ['distribution_id' => $distributionId],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c15');
                $orchestrator->awaitGate('dispatch-publication-entered', [$workerId]);

                $reserved = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $reservationPersistedBeforePublication = $reserved?->status === 'planned'
                    && (int) $reserved?->dispatch_count === 1
                    && $reserved?->dispatch_reserved_until !== null;
                $attemptsBeforeRecovery = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->count();
                $interrupted = $orchestrator->terminate($workerId, 'publication_interrupted');

                DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->update(['dispatch_reserved_until' => now()->subSecond()]);

                $publishedJobs = 0;
                $dispatcher = \Mockery::mock(Dispatcher::class);
                $dispatcher->shouldReceive('dispatch')
                    ->once()
                    ->andReturnUsing(static function (mixed $job) use (&$publishedJobs): mixed {
                        if (! $job instanceof SendNotificationDistribution) {
                            throw new \RuntimeException('Le scheduler a soumis un job inattendu.');
                        }

                        $publishedJobs++;

                        return $job;
                    });
                app()->instance(Dispatcher::class, $dispatcher);
                $recoveredDispatches = app(NotificationDistributionScheduler::class)->dispatchDue(10);
                $recovered = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attemptsAfterRecovery = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->count();
                $invariants = [
                    'reservation_was_committed_before_publication' => $reservationPersistedBeforePublication,
                    'publication_worker_was_terminated_while_blocked' => $interrupted->errorCode
                        === 'publication_interrupted',
                    'maintenance_can_recover_expired_reservation' => $recoveredDispatches === 1
                        && (int) $recovered?->dispatch_count === 2
                        && $recovered?->dispatch_reserved_until !== null,
                    'no_false_success_or_attempt_was_written' => $recovered?->status === 'planned'
                        && $recovered?->processed_at === null
                        && $attemptsBeforeRecovery === 0
                        && $attemptsAfterRecovery === 0,
                    'recovery_published_one_job_in_parent_process' => $publishedJobs === 1,
                ];

                $orchestrator->report(
                    [
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attemptsAfterRecovery,
                        'publication_interrupted' => true,
                        'reservation_before_interruption' => $reserved?->dispatch_count,
                        'recovered_dispatches' => $recoveredDispatches,
                        'published_recovery_jobs' => $publishedJobs,
                        'final_status' => $recovered?->status,
                    ],
                    $invariants,
                    $repetition,
                );

                $this->assertTrue($reservationPersistedBeforePublication);
                $this->assertSame('publication_interrupted', $interrupted->errorCode);
                $this->assertSame(1, $recoveredDispatches);
                $this->assertSame(2, (int) $recovered?->dispatch_count);
                $this->assertSame('planned', $recovered?->status);
                $this->assertNull($recovered?->processed_at);
                $this->assertSame(0, $attemptsBeforeRecovery);
                $this->assertSame(0, $attemptsAfterRecovery);
                $this->assertSame(1, $publishedJobs);
                $this->assertIndependentConnections($orchestrator->results(), 1);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
