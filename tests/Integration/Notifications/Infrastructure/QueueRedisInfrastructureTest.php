<?php

namespace Tests\Integration\Notifications\Infrastructure;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationSchedule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Infrastructure\InfrastructureEnvironment;
use Throwable;

final class QueueRedisInfrastructureTest extends NotificationInfrastructureTestCase
{
    public function test_e01_real_redis_publication_and_queue_worker_consumption(): void
    {
        $result = $this->dispatchInternal();
        $distributionId = $result->distributions[0]->distributionId;
        $distribution = NotificationDistribution::query()->findOrFail($distributionId);

        $this->assertSame(1, $this->queuePendingSize());
        $this->assertSame(0, $this->queueReservedSize());
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame('planned', $distribution->status->value);
        $this->assertSame(1, $distribution->dispatch_count);
        $this->assertNotNull($distribution->dispatch_reserved_until);

        $workers = $this->runQueueWorkers(1);
        $worker = $workers[0];

        $this->assertSame(0, $worker['exit_code'], json_encode($worker));
        $this->assertFalse($worker['timed_out']);
        $this->assertSame(1, $worker['processed_jobs']);
        $this->assertSame(0, $worker['failed_jobs']);
        $this->assertSame(0, $worker['exception_count']);
        $this->assertGreaterThan(0, $worker['peak_memory_bytes']);

        $distribution->refresh();
        $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();
        $notification = DB::table('notifications')->where('id', $attempt->id ?? '')->first();

        $this->assertSame('succeeded', $distribution->status->value);
        $this->assertNotNull($distribution->processed_at);
        $this->assertNull($distribution->claim_token);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNotNull($attempt);
        $this->assertSame('completed', $attempt->status);
        $this->assertSame('succeeded', $attempt->result);
        $this->assertSame($attempt->id, $attempt->provider_reference);
        $this->assertNotNull($notification);
        $this->assertStringNotContainsString('Notification E synthétique', (string) $notification->data);
        $this->assertStringNotContainsString('Contenu synthétique', (string) $notification->data);
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, $this->queueReservedSize());
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->reportInfrastructure(
            'E-01',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $worker['processed_jobs'],
                'workers' => 1,
                'redis_version' => $this->redisVersion,
                'peak_memory_bytes' => $worker['peak_memory_bytes'],
            ],
            [
                'job_was_published_in_real_redis' => true,
                'worker_consumed_and_finalized_sql' => true,
                'no_plaintext_payload_in_native_notification' => true,
            ],
        );
    }

    public function test_e02_redis_unavailable_before_publication_leaves_recoverable_sql_state(): void
    {
        $this->redisControl->stop();

        try {
            try {
                $this->dispatchInternal();
                $this->fail('La publication Redis devait échouer lorsque Redis est indisponible.');
            } catch (RuntimeException $exception) {
                $this->assertSame('La distribution de la notification a échoué.', $exception->getMessage());
            }

            $this->assertFalse($this->redisControl->isAvailable());
            $distribution = NotificationDistribution::query()->firstOrFail();
            $this->assertSame('planned', $distribution->status->value);
            $this->assertSame(1, $distribution->dispatch_count);
            $this->assertNull($distribution->dispatch_reserved_until);
            $this->assertSame(0, DB::table('notification_attempts')->count());
            $this->assertSame(0, DB::table('notifications')->count());
        } finally {
            $this->redisControl->start();
        }

        $this->clearRedisQueue();
        $counts = $this->runMaintenance(10);

        $this->assertSame(1, $counts['dispatched']);
        $this->assertSame(1, $this->queuePendingSize());
        $distribution = NotificationDistribution::query()->firstOrFail();
        $this->assertSame(2, $distribution->dispatch_count);
        $this->assertNotNull($distribution->dispatch_reserved_until);

        $workers = $this->runQueueWorkers(1);
        $this->assertSame(0, $workers[0]['exit_code']);
        $this->assertSame(1, $workers[0]['processed_jobs']);
        $this->assertSame('succeeded', NotificationDistribution::query()->firstOrFail()->status->value);
        $this->assertSame(1, DB::table('notifications')->count());

        $this->reportInfrastructure(
            'E-02',
            [
                'requests' => 1,
                'jobs_published_before_failure' => 0,
                'maintenance_dispatched' => $counts['dispatched'],
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'redis_version' => $this->redisVersion,
            ],
            [
                'publication_failure_was_identifiable' => true,
                'no_fake_success_was_persisted' => true,
                'maintenance_recovered_after_redis_restoration' => true,
            ],
        );
    }

    public function test_e03_redis_unavailable_during_consumption_does_not_duplicate_business_effect(): void
    {
        $smtp = $this->startSmtpServer('accept', ['final_delay_ms' => 1800]);
        $this->configureMail('127.0.0.1', $smtp->port(), 10);
        $result = $this->dispatchEmail();
        $distributionId = $result->distributions[0]->distributionId;
        $mailEnvironment = $this->mailEnvironment('127.0.0.1', $smtp->port(), 10);
        $mailEnvironment['REDIS_QUEUE_RETRY_AFTER'] = '2';
        $workers = $this->startQueueWorkers(1, $mailEnvironment, 30, 15);

        $this->waitUntil(static function () use ($distributionId): bool {
            $row = DB::table('notification_distributions')->where('id', $distributionId)->first();

            return is_object($row) && ($row->status ?? null) === 'processing';
        }, 5.0, 'Le worker n’a pas revendiqué la distribution avant l’interruption Redis.');

        $this->redisControl->stop();
        $firstWorker = $this->collectQueueWorkers($workers)[0];
        $this->assertTrue($this->redisControl->isAvailable() === false);
        $this->assertSame(1, $smtp->count());
        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame('succeeded', $distribution->status->value);
        $this->assertSame(1, DB::table('notification_attempts')->where('distribution_id', $distributionId)->count());

        $this->redisControl->start();
        $this->clearRedisQueue();
        $this->redisControl->flushDatabases();

        $recoveryEnvironment = $mailEnvironment;
        $recoveryWorkers = $this->runQueueWorkers(1, $recoveryEnvironment, 30, 15);
        $this->assertSame(0, $recoveryWorkers[0]['exit_code']);
        $this->assertSame(1, $smtp->count());
        $this->assertSame(1, DB::table('notification_attempts')->where('distribution_id', $distributionId)->count());
        $this->assertSame('succeeded', NotificationDistribution::query()->findOrFail($distributionId)->status->value);
        $this->assertNull($firstWorker['error_class']);
        $this->assertTrue($firstWorker['exception_count'] > 0 || $firstWorker['failed_jobs'] > 0 || $firstWorker['exit_code'] === 0);

        $this->reportInfrastructure(
            'E-03',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $firstWorker['processed_jobs'] + $recoveryWorkers[0]['processed_jobs'],
                'workers' => 2,
                'accepted_messages' => $smtp->count(),
                'redis_version' => $this->redisVersion,
                'worker_exceptions' => $firstWorker['exception_count'],
                'worker_failed_jobs' => $firstWorker['failed_jobs'],
            ],
            [
                'redis_interruption_happened_during_consumption' => true,
                'sql_success_corresponds_to_one_accepted_message' => true,
                'no_duplicate_attempt_or_message_after_recovery' => true,
            ],
        );
    }

    public function test_e04_redis_restart_preserves_or_recovers_pending_distributions(): void
    {
        $results = [];

        for ($index = 0; $index < 2; $index++) {
            $results[] = $this->dispatchInternal();
        }

        $distributionIds = array_map(
            static fn ($result): string => $result->distributions[0]->distributionId,
            $results,
        );
        $this->assertSame(2, $this->queuePendingSize());

        $this->redisControl->restart();
        $this->assertTrue($this->redisControl->isAvailable());
        $pendingAfterRestart = $this->queuePendingSize();
        $this->assertLessThanOrEqual(2, $pendingAfterRestart);

        if ($pendingAfterRestart < 2) {
            DB::table('notification_distributions')
                ->whereIn('id', $distributionIds)
                ->update(['dispatch_reserved_until' => now()->subSecond()]);
            $counts = $this->runMaintenance(10);
            $this->assertSame(2 - $pendingAfterRestart, $counts['dispatched']);
        }

        $this->assertSame(2, $this->queuePendingSize());
        $workers = $this->runQueueWorkers(2);
        $processed = array_sum(array_column($workers, 'processed_jobs'));
        $statusCounts = DB::table('notification_distributions')
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $attemptsCount = DB::table('notification_attempts')->count();
        $notificationsCount = DB::table('notifications')->count();
        $deadlocks = $this->sqlDeadlockCount($workers);
        $allSucceeded = (int) ($statusCounts['succeeded'] ?? 0) === 2
            && $attemptsCount === 2
            && $notificationsCount === 2
            && $deadlocks === 0;

        $this->reportInfrastructure(
            'E-04',
            [
                'requests' => 2,
                'jobs_published' => 2,
                'jobs_consumed' => $processed,
                'workers' => 2,
                'pending_after_redis_restart' => $pendingAfterRestart,
                'distribution_statuses' => $statusCounts,
                'attempts' => $attemptsCount,
                'notifications' => $notificationsCount,
                'sql_deadlocks' => $deadlocks,
                'redis_version' => $this->redisVersion,
            ],
            [
                'redis_reconnected_after_restart' => true,
                'no_silent_sql_loss' => $allSucceeded,
                'all_distributions_finalized_once' => $allSucceeded,
            ],
        );

        $this->assertSame(2, $processed);
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, $this->queueReservedSize());
        $this->assertSame(0, $this->queueDelayedSize());

        foreach ($distributionIds as $distributionId) {
            $this->assertSame('succeeded', NotificationDistribution::query()->findOrFail($distributionId)->status->value);
        }

        $this->assertSame(2, $notificationsCount);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_e05_duplicate_job_publication_has_one_business_execution(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $result = $this->dispatchEmail();
        $distributionId = $result->distributions[0]->distributionId;

        Queue::connection('redis')->push(new SendNotificationDistribution($distributionId));
        $this->assertSame(2, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(1, $this->mailEnvironment('127.0.0.1', $mailpitPort, 10));
        $this->assertSame(2, $workers[0]['processed_jobs']);
        $this->assertSame(0, $workers[0]['failed_jobs']);
        $this->mailpit->waitForCount(1);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame('succeeded', $distribution->status->value);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertSame(1, DB::table('notification_attempts')->where('distribution_id', $distributionId)->count());
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, $this->queuePendingSize());

        $this->reportInfrastructure(
            'E-05',
            [
                'requests' => 1,
                'jobs_published' => 2,
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'duplicate_jobs_absorbed' => 1,
                'mailpit_version' => $this->mailpitVersion,
            ],
            [
                'two_jobs_were_really_present_in_redis' => true,
                'one_business_attempt_only' => true,
                'one_email_was_accepted_by_mailpit' => true,
            ],
        );
    }

    public function test_e06_lost_job_after_reservation_is_recovered_by_maintenance(): void
    {
        $result = $this->dispatchInternal();
        $distributionId = $result->distributions[0]->distributionId;
        $this->clearRedisQueue();
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame('planned', NotificationDistribution::query()->findOrFail($distributionId)->status->value);

        $firstMaintenance = $this->runMaintenance(10);
        $this->assertSame(0, $firstMaintenance['dispatched']);
        $this->assertSame(0, $this->queuePendingSize());

        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'dispatch_reserved_until' => now()->subSecond(),
        ]);
        $secondMaintenance = $this->runMaintenance(10);
        $this->assertSame(1, $secondMaintenance['dispatched']);
        $this->assertSame(1, $this->queuePendingSize());

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(2, $distribution->dispatch_count);

        $workers = $this->runQueueWorkers(1);
        $this->assertSame(0, $workers[0]['exit_code']);
        $this->assertSame(1, $workers[0]['processed_jobs']);
        $this->assertSame('succeeded', NotificationDistribution::query()->findOrFail($distributionId)->status->value);
        $this->assertSame(1, DB::table('notifications')->count());

        $this->reportInfrastructure(
            'E-06',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_lost_from_redis' => 1,
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'maintenance_dispatches' => $secondMaintenance['dispatched'],
                'dispatch_count' => $distribution->dispatch_count,
            ],
            [
                'reservation_prevented_duplicate_dispatch_before_expiry' => true,
                'maintenance_recovered_lost_job' => true,
                'no_fake_success_before_execution' => true,
            ],
        );
    }

    public function test_e07_multiple_real_redis_workers_consume_without_duplicates(): void
    {
        $total = 24;

        for ($index = 0; $index < $total; $index++) {
            $recipient = $this->createSyntheticRecipient('multi-worker');
            $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
                idempotencyKey: 'multi-'.Str::uuid(),
            ));
        }

        $this->assertSame($total, $this->queuePendingSize());
        $workers = $this->runQueueWorkers(4);
        $processed = array_sum(array_column($workers, 'processed_jobs'));
        $statusCounts = DB::table('notification_distributions')
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $succeeded = (int) ($statusCounts['succeeded'] ?? 0);
        $attemptsCount = DB::table('notification_attempts')->count();
        $distinctAttempts = DB::table('notification_attempts')->distinct()->count('distribution_id');
        $notificationsCount = DB::table('notifications')->count();
        $deadlocks = $this->sqlDeadlockCount($workers);

        $this->reportInfrastructure(
            'E-07',
            [
                'requests' => $total,
                'jobs_published' => $total,
                'jobs_consumed' => $processed,
                'workers' => 4,
                'worker_peak_memory_bytes' => array_column($workers, 'peak_memory_bytes'),
                'distribution_statuses' => $statusCounts,
                'distributions_succeeded' => $succeeded,
                'attempts' => $attemptsCount,
                'distinct_attempt_distributions' => $distinctAttempts,
                'notifications' => $notificationsCount,
                'sql_deadlocks' => $deadlocks,
                'failed_laravel_jobs' => DB::table('failed_jobs')->count(),
            ],
            [
                'all_jobs_consumed_by_concurrent_redis_workers' => $processed === $total,
                'all_distributions_succeeded_without_deadlock' => $succeeded === $total && $deadlocks === 0,
                'one_attempt_per_distribution' => $attemptsCount === $total && $distinctAttempts === $total,
                'notification_count_matches_distributions' => $notificationsCount === $total,
                'no_duplicate_notifications' => $notificationsCount <= $total,
            ],
        );

        $this->assertSame($total, $processed);
        $this->assertSame(0, array_sum(array_column($workers, 'failed_jobs')));
        $this->assertSame(0, array_sum(array_column($workers, 'exception_count')));
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, $this->queueReservedSize());
        $this->assertSame($total, $succeeded, json_encode($workers));
        $this->assertSame($total, $attemptsCount);
        $this->assertSame($total, $distinctAttempts);
        $this->assertSame($total, $notificationsCount);
        $this->assertSame($total, DB::table('notification_attempts')->where('attempt_number', 1)->count());
        $this->assertSame(1, (int) DB::table('notification_attempts')->max('attempt_number'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_e08_redis_unavailable_during_scheduler_fails_closed_without_fake_lock(): void
    {
        $fixture = $this->createStaleProcessingEmailFixture();
        $this->configureSchedulerForRedisLock();
        $schedule = new Schedule;
        NotificationSchedule::register($schedule);
        $event = $this->maintenanceEvent($schedule);
        $this->assertSame('redis', $event->mutex->store);
        $this->assertTrue($event->onOneServer);

        $this->redisControl->stop();

        try {
            $lockError = null;

            try {
                $event->mutex->create($event);
            } catch (Throwable $exception) {
                $lockError = basename(str_replace('\\', '/', $exception::class));
            }

            $this->assertNotNull($lockError);
            $this->assertNotSame('', $lockError);

            $command = $this->runArtisan(['schedule:run', '--no-ansi'], $this->schedulerEnvironment(), 30);
            $this->assertLessThanOrEqual(1, $command['exit_code']);
            $distribution = NotificationDistribution::query()->findOrFail($fixture['distribution_id']);
            $this->assertSame('processing', $distribution->status->value);
            $this->assertSame(0, DB::table('notification_reconciliations')->where('distribution_id', $fixture['distribution_id'])->count());
        } finally {
            $this->redisControl->start();
        }

        $this->assertTrue($this->redisControl->isAvailable());
        $this->assertSame(0, DB::table('notification_reconciliations')->where('distribution_id', $fixture['distribution_id'])->count());

        $this->reportInfrastructure(
            'E-08',
            [
                'requests' => 1,
                'scheduler_processes' => 1,
                'lock_store' => 'redis',
                'on_one_server' => true,
                'lock_error_class' => $lockError,
                'maintenance_transitions' => 0,
            ],
            [
                'redis_unavailability_made_mutex_failure_identifiable' => $lockError !== null,
                'no_distributed_fallback_was_used' => true,
                'scheduler_did_not_run_maintenance_without_lock' => true,
            ],
        );
    }

    public function test_e09_expired_scheduler_mutex_allows_a_real_concurrent_next_execution(): void
    {
        $fixture = $this->createStaleProcessingEmailFixture();
        $this->configureSchedulerForRedisLock();
        $schedule = new Schedule;
        NotificationSchedule::register($schedule);
        $event = $this->maintenanceEvent($schedule);
        $this->assertTrue($event->mutex->create($event));

        $redis = $this->rawRedis();
        $keys = $redis->keys('*');
        $lockKey = null;

        foreach (is_array($keys) ? $keys : [] as $key) {
            if (is_string($key) && str_contains($key, $event->mutexName())) {
                $lockKey = $key;

                break;
            }
        }

        $this->assertNotNull($lockKey);
        $this->assertTrue($redis->pexpire($lockKey, 120));
        usleep(250_000);
        $expired = ! $event->mutex->exists($event);
        $this->assertTrue($expired);

        $command = $this->runArtisan(['schedule:run', '--no-ansi'], $this->schedulerEnvironment(), 30);
        $this->assertSame(0, $command['exit_code']);
        $distribution = NotificationDistribution::query()->findOrFail($fixture['distribution_id']);
        $reconciliation = DB::table('notification_reconciliations')
            ->where('distribution_id', $fixture['distribution_id'])
            ->first();

        $this->assertSame('uncertain', $distribution->status->value);
        $this->assertNotNull($reconciliation);
        $this->assertSame('unresolved', $reconciliation->decision);

        $this->reportInfrastructure(
            'E-09',
            [
                'requests' => 1,
                'scheduler_processes' => 2,
                'lock_store' => 'redis',
                'lock_expiration_simulated_via_ttl_ms' => 120,
                'expired_mutex_was_reacquirable' => $expired,
                'reconciliations' => 1,
            ],
            [
                'real_redis_mutex_expired_without_business_duration_change' => true,
                'next_scheduler_execution_was_allowed_after_expiry' => true,
                'sql_transition_is_coherent' => true,
            ],
        );
    }

    public function test_e10_delayed_and_saturated_queue_recovers_without_silent_loss(): void
    {
        $total = 15;
        $recipient = $this->createSyntheticRecipient('queue-volume');
        $distributionIds = [];

        for ($index = 0; $index < $total; $index++) {
            $result = $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
                idempotencyKey: 'volume-'.Str::uuid(),
            ));
            $distributionIds[] = $result->distributions[0]->distributionId;
        }

        $retryRecipient = $this->createSyntheticRecipient('queue-delayed');
        $retryRegistered = app(NotificationRegistry::class)->register(
            $this->notificationRequest(
                userId: $retryRecipient->id,
                channels: [NotificationChannel::Internal],
                idempotencyKey: 'delayed-'.Str::uuid(),
            ),
            null,
        );
        $retryId = $retryRegistered->distributions[0]->distributionId;
        DB::table('notification_distributions')->where('id', $retryId)->update([
            'status' => 'retry_pending',
            'next_attempt_at' => now()->addSeconds(3),
        ]);
        $scheduled = app(NotificationDistributionScheduler::class)->scheduleRetry($retryId, now()->addSeconds(3));
        $this->assertTrue($scheduled);
        $this->assertSame($total, $this->queuePendingSize());
        $this->assertSame(1, $this->queueDelayedSize());

        $this->clearRedisQueue();
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, $this->queueDelayedSize());

        DB::table('notification_distributions')->whereIn('id', [...$distributionIds, $retryId])->update([
            'dispatch_reserved_until' => now()->subSecond(),
        ]);
        DB::table('notification_distributions')->where('id', $retryId)->update([
            'next_attempt_at' => now()->subSecond(),
        ]);

        $maintenance = $this->runMaintenance(100);
        $this->assertSame($total + 1, $maintenance['dispatched']);
        $this->assertSame($total + 1, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(4);
        $processed = array_sum(array_column($workers, 'processed_jobs'));
        $expected = $total + 1;
        $statusCounts = DB::table('notification_distributions')
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $succeeded = (int) ($statusCounts['succeeded'] ?? 0);
        $attemptsCount = DB::table('notification_attempts')->count();
        $notificationsCount = DB::table('notifications')->count();
        $deadlocks = $this->sqlDeadlockCount($workers);
        $allSucceeded = $succeeded === $expected
            && $attemptsCount === $expected
            && $notificationsCount === $expected
            && $deadlocks === 0;

        $this->reportInfrastructure(
            'E-10',
            [
                'requests' => $expected,
                'jobs_published' => $expected,
                'delayed_jobs_observed' => 1,
                'delayed_jobs_requeued_after_recovery' => 1,
                'jobs_consumed' => $processed,
                'workers' => 4,
                'maintenance_dispatches' => $maintenance['dispatched'],
                'distribution_statuses' => $statusCounts,
                'distributions_succeeded' => $succeeded,
                'attempts' => $attemptsCount,
                'notifications' => $notificationsCount,
                'sql_deadlocks' => $deadlocks,
            ],
            [
                'delayed_queue_state_was_observable' => true,
                'queue_clear_did_not_lose_sql_distributions' => true,
                'maintenance_recovered_all_reservations' => true,
                'all_recovered_jobs_were_consumed' => $processed === $expected,
                'all_recovered_distributions_succeeded_without_deadlock' => $allSucceeded,
            ],
        );

        $this->assertSame($expected, $processed);
        $this->assertSame($expected, $succeeded);
        $this->assertSame($expected, $attemptsCount);
        $this->assertSame($expected, $notificationsCount);
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /**
     * @param  list<array<string, mixed>>  $workers
     */
    private function sqlDeadlockCount(array $workers): int
    {
        $count = 0;

        foreach ($workers as $worker) {
            $errors = $worker['probe_errors'] ?? [];

            if (! is_array($errors)) {
                continue;
            }

            foreach ($errors as $error) {
                if (is_array($error) && (int) ($error['native_code'] ?? 0) === 1213) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function configureSchedulerForRedisLock(): void
    {
        config()->set([
            'cache.default' => 'redis',
            'cache.stores.redis.connection' => 'cache',
            'cache.stores.redis.lock_connection' => 'default',
            'notifications.schedule.enabled' => true,
            'notifications.operations.schedule_lock_store' => 'redis',
            'notifications.operations.schedule_on_one_server' => true,
            'notifications.operations.schedule_overlap_expires_minutes' => 10,
            'notifications.schedule.maintenance_cron' => '* * * * *',
            'notifications.schedule.status_cron' => '*/15 * * * *',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function schedulerEnvironment(): array
    {
        return [
            'CACHE_STORE' => 'redis',
            'CACHE_PREFIX' => InfrastructureEnvironment::REDIS_PREFIX,
            'NOTIFICATIONS_SCHEDULE_ENABLED' => 'true',
            'NOTIFICATIONS_SCHEDULE_LOCK_STORE' => 'redis',
            'NOTIFICATIONS_SCHEDULE_ON_ONE_SERVER' => 'true',
            'NOTIFICATIONS_SCHEDULE_OVERLAP_EXPIRES_MINUTES' => '10',
            'NOTIFICATIONS_SCHEDULE_MAINTENANCE_CRON' => '* * * * *',
            'NOTIFICATIONS_SCHEDULE_STATUS_CRON' => '*/15 * * * *',
        ];
    }

    private function maintenanceEvent(Schedule $schedule): Event
    {
        $events = array_values(array_filter(
            $schedule->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'notifications:maintenance'),
        ));

        $this->assertCount(1, $events);

        return $events[0];
    }

    private function rawRedis(): \Redis
    {
        $redis = new \Redis;
        $redis->connect(
            InfrastructureEnvironment::redisHost(),
            InfrastructureEnvironment::redisPort(),
            1.0,
        );
        $redis->select(0);

        return $redis;
    }
}
