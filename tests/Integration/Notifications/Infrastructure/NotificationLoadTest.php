<?php

namespace Tests\Integration\Notifications\Infrastructure;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationDistribution;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Infrastructure\InfrastructureEnvironment;

final class NotificationLoadTest extends NotificationInfrastructureTestCase
{
    public function test_load_standard_100_requests_with_4_workers(): void
    {
        $this->runLoadScenario('E-LOAD-100', 100, 4);
    }

    public function test_load_standard_500_requests_with_8_workers(): void
    {
        $this->runLoadScenario('E-LOAD-500', 500, 8);
    }

    public function test_load_standard_1000_requests_with_16_workers(): void
    {
        $this->runLoadScenario('E-LOAD-1000', 1_000, 16);
    }

    private function runLoadScenario(string $scenario, int $requests, int $workers): void
    {
        $profile = strtolower(trim((string) (getenv('SQL_CONCURRENCY_PROFILE') ?: 'standard')));
        $this->assertSame('standard', $profile, 'Les tests de charge E sont exécutés uniquement en profil STANDARD.');

        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $acceptedBaseline = $this->mailpit->smtpAcceptedCount();
        $rejectedBaseline = $this->mailpit->smtpRejectedCount();
        $recipient = $this->createSyntheticRecipient('load-e');
        $queueingStarted = [];
        $publicationMs = 0.0;
        $publicationEvents = 0;

        Event::listen(JobQueueing::class, static function (JobQueueing $event) use (&$queueingStarted): void {
            if (is_object($event->job)) {
                $queueingStarted[spl_object_id($event->job)] = microtime(true);
            }
        });
        Event::listen(JobQueued::class, static function (JobQueued $event) use (&$queueingStarted, &$publicationMs, &$publicationEvents): void {
            if (! is_object($event->job)) {
                return;
            }

            $objectId = spl_object_id($event->job);

            if (! isset($queueingStarted[$objectId])) {
                return;
            }

            $publicationMs += (microtime(true) - $queueingStarted[$objectId]) * 1000;
            $publicationEvents++;
            unset($queueingStarted[$objectId]);
        });

        $dispatchStartedAt = microtime(true);
        $distributionIds = [];

        for ($index = 0; $index < $requests; $index++) {
            $result = $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                idempotencyKey: $scenario.'-'.Str::uuid(),
                title: sprintf('Charge STANDARD %s #%04d', $scenario, $index + 1),
            ));
            $distributionIds[] = $result->distributions[0]->distributionId;
        }

        $dispatchFinishedAt = microtime(true);
        $dispatchMs = ($dispatchFinishedAt - $dispatchStartedAt) * 1000;
        $creationMs = max(0.0, $dispatchMs - $publicationMs);

        $duplicateStartedAt = microtime(true);
        Queue::connection('redis')->push(new SendNotificationDistribution($distributionIds[0]));
        $duplicatePushMs = (microtime(true) - $duplicateStartedAt) * 1000;
        $this->assertSame($requests + 1, $this->queuePendingSize());

        $workersStartedAt = microtime(true);
        $workerProcesses = $this->startQueueWorkers(
            $workers,
            $this->mailEnvironment('127.0.0.1', $mailpitPort, 10),
            600,
            60,
        );
        $workerResults = $this->collectQueueWorkers($workerProcesses);
        $workersFinishedAt = microtime(true);
        $processed = array_sum(array_column($workerResults, 'processed_jobs'));
        $failedJobs = array_sum(array_column($workerResults, 'failed_jobs'));
        $workerExceptions = array_sum(array_column($workerResults, 'exception_count'));
        $sqlErrors = array_sum(array_column($workerResults, 'probe_error_count'));
        $this->assertSame($requests + 1, $processed, json_encode($workerResults));
        $this->assertSame(0, $failedJobs);
        $this->assertSame(0, $workerExceptions);
        $this->assertSame(0, $sqlErrors);
        $this->assertSame(0, array_sum(array_column($workerResults, 'timed_out')));

        $this->mailpit->waitForSmtpAcceptedCount($acceptedBaseline, $requests, 15.0);
        $acceptedMessages = $this->mailpit->smtpAcceptedCount() - $acceptedBaseline;
        $rejectedMessages = $this->mailpit->smtpRejectedCount() - $rejectedBaseline;
        $retainedMessages = $this->mailpit->count();
        $this->assertSame($requests, $acceptedMessages);
        $this->assertSame(0, $rejectedMessages);
        $this->assertGreaterThan(0, $retainedMessages);
        $this->assertLessThanOrEqual($requests, $retainedMessages);
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, $this->queueReservedSize());
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame($requests, DB::table('notification_requests')->count());
        $this->assertSame($requests, DB::table('notification_distributions')->where('status', 'succeeded')->count());
        $this->assertSame($requests, DB::table('notification_attempts')->where('status', 'completed')->where('result', 'succeeded')->count());
        $this->assertSame($requests, DB::table('notification_attempts')->whereNotNull('provider_reference')->distinct()->count('provider_reference'));
        $this->assertSame(0, DB::table('notification_distributions')->where('status', 'uncertain')->count());
        $this->assertSame(0, DB::table('notification_distributions')->where('status', 'retry_pending')->count());
        $this->assertSame(0, DB::table('notifications')->count());

        $firstJobStarts = array_filter(array_column($workerResults, 'first_job_started_at'), 'is_float');
        $lastJobFinishes = array_filter(array_column($workerResults, 'last_job_processed_at'), 'is_float');
        $this->assertNotSame([], $firstJobStarts);
        $this->assertNotSame([], $lastJobFinishes);
        $firstJobStartedAt = (float) min($firstJobStarts);
        $lastJobFinishedAt = (float) max($lastJobFinishes);
        $queueWaitMs = max(0.0, ($firstJobStartedAt - $dispatchFinishedAt) * 1000);
        $executionMs = max(0.0, ($lastJobFinishedAt - $firstJobStartedAt) * 1000);
        $endToEndMs = max(1.0, ($workersFinishedAt - $dispatchStartedAt) * 1000);
        $peakMemory = array_column($workerResults, 'peak_memory_bytes');
        $finalizationSqlMs = array_sum(array_column($workerResults, 'finalization_sql_ms'));
        $finalizationUpdates = array_sum(array_column($workerResults, 'finalization_updates'));
        $this->assertGreaterThanOrEqual($requests * 2, $finalizationUpdates);

        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $recoveryDistribution = $this->dispatchInternal();
        $recoveryId = $recoveryDistribution->distributions[0]->distributionId;
        $this->clearRedisQueue();
        DB::table('notification_distributions')->where('id', $recoveryId)->update([
            'dispatch_reserved_until' => now()->subSecond(),
        ]);
        $recoveryStartedAt = microtime(true);
        $recoveryMaintenance = $this->runMaintenance(10);
        $recoveryWorkers = $this->runQueueWorkers(1);
        $recoveryMs = (microtime(true) - $recoveryStartedAt) * 1000;
        $this->assertSame(1, $recoveryMaintenance['dispatched']);
        $this->assertSame(1, $recoveryWorkers[0]['processed_jobs']);
        $this->assertSame('succeeded', NotificationDistribution::query()->findOrFail($recoveryId)->status->value);
        $this->assertSame(1, DB::table('notifications')->count());

        $this->reportInfrastructure(
            $scenario,
            [
                'profile' => 'standard',
                'requests' => $requests,
                'workers' => $workers,
                'jobs_published' => $requests + 1,
                'jobs_consumed' => $processed,
                'duplicates_absorbed' => max(0, $processed - $requests),
                'retries' => 0,
                'uncertain_distributions' => 0,
                'accepted_messages' => $acceptedMessages,
                'retained_messages' => $retainedMessages,
                'smtp_rejected_messages' => $rejectedMessages,
                'creation_ms' => round($creationMs, 3),
                'publication_ms' => round($publicationMs + $duplicatePushMs, 3),
                'dispatch_total_ms' => round($dispatchMs, 3),
                'publication_events' => $publicationEvents,
                'queue_wait_ms' => round($queueWaitMs, 3),
                'execution_ms' => round($executionMs, 3),
                'finalization_ms_total' => round($finalizationSqlMs, 3),
                'finalization_ms_average' => round($finalizationSqlMs / $requests, 3),
                'finalization_updates' => $finalizationUpdates,
                'end_to_end_ms' => round($endToEndMs, 3),
                'throughput_requests_per_second' => round($requests / ($endToEndMs / 1000), 3),
                'worker_peak_memory_bytes' => $peakMemory,
                'worker_peak_memory_max_bytes' => max($peakMemory),
                'worker_peak_memory_sum_bytes' => array_sum($peakMemory),
                'redis_errors' => 0,
                'sql_errors' => $sqlErrors,
                'worker_exceptions' => $workerExceptions,
                'recovery_requests' => 1,
                'recovery_dispatches' => $recoveryMaintenance['dispatched'],
                'recovery_jobs_consumed' => $recoveryWorkers[0]['processed_jobs'],
                'recovery_ms' => round($recoveryMs, 3),
                'redis_version' => $this->redisVersion,
                'mailpit_version' => $this->mailpitVersion,
            ],
            [
                'real_redis_queue_used' => true,
                'all_requests_persisted_in_real_registry' => true,
                'all_jobs_consumed_by_real_workers' => $processed === $requests + 1,
                'duplicate_job_was_absorbed' => $processed - $requests === 1,
                'all_messages_accepted_by_mailpit_once' => $acceptedMessages === $requests && $rejectedMessages === 0,
                'no_retry_or_uncertain_distribution_in_normal_load' => true,
                'recovery_after_lost_queue_job_succeeded' => true,
            ],
        );
    }
}
