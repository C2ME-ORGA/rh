<?php

namespace Tests\Integration\Notifications\Infrastructure;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Infrastructure\InfrastructureEnvironment;
use Tests\Support\Infrastructure\ProgrammableSmtpServer;

final class CombinedIncidentTest extends NotificationInfrastructureTestCase
{
    public function test_e33_redis_unavailable_then_restored_recovers_distributions(): void
    {
        $this->redisControl->stop();
        $failures = 0;

        try {
            for ($index = 0; $index < 3; $index++) {
                $recipient = $this->createSyntheticRecipient('e33');

                try {
                    $this->dispatch($this->notificationRequest(
                        userId: $recipient->id,
                        channels: [NotificationChannel::Internal],
                        idempotencyKey: 'e33-'.Str::uuid(),
                    ));
                    $this->fail('La publication Redis devait échouer lorsque Redis est indisponible.');
                } catch (\RuntimeException $exception) {
                    $this->assertSame('La distribution de la notification a échoué.', $exception->getMessage());
                    $failures++;
                }
            }

            $this->assertSame(3, $failures);
            $this->assertSame(3, DB::table('notification_distributions')->where('status', 'planned')->count());
            $this->assertSame(0, DB::table('notification_distributions')->whereNotNull('dispatch_reserved_until')->count());
            $this->assertSame(0, DB::table('notification_attempts')->count());
        } finally {
            $this->redisControl->start();
        }

        $this->clearRedisQueue();
        $maintenance = $this->runMaintenance(10);
        $this->assertSame(3, $maintenance['dispatched']);
        $this->assertSame(3, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(1);
        $this->assertSame(0, $workers[0]['exit_code'], json_encode($workers[0]));
        $this->assertSame(3, $workers[0]['processed_jobs']);
        $this->assertSame(0, $workers[0]['failed_jobs']);

        $this->assertSame(3, DB::table('notification_distributions')->where('status', 'succeeded')->count());
        $this->assertSame(3, DB::table('notification_attempts')->count());
        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->reportInfrastructure(
            'E-33',
            [
                'requests' => 3,
                'jobs_published_before_recovery' => 0,
                'publication_failures' => $failures,
                'maintenance_dispatches' => $maintenance['dispatched'],
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'distributions_succeeded' => 3,
                'redis_version' => $this->redisVersion,
            ],
            [
                'redis_publication_failure_was_explicit' => $failures === 3,
                'distributions_remained_planned_without_fake_success' => true,
                'maintenance_recovered_all_distributions_after_restoration' => true,
                'all_recovered_jobs_were_consumed' => true,
            ],
        );
    }

    public function test_e34_smtp_unavailable_then_restored_resumes_only_allowed_states(): void
    {
        $temporary = $this->startSmtpServer('temporary', ['code' => 451, 'fail_stage' => 'rcpt']);
        $retry = $this->attemptEmailThroughQueue('127.0.0.1', $temporary->port(), 10);
        $this->assertSame('retry_pending', $retry['distribution']->status->value);

        $unavailablePort = ProgrammableSmtpServer::findFreePort();
        $uncertain = $this->attemptEmailThroughQueue('127.0.0.1', $unavailablePort, 3);
        $this->assertSame('uncertain', $uncertain['distribution']->status->value);
        $this->assertSame('transport_ambiguous', $uncertain['attempt']->result_code);

        $this->stopSmtpServer($temporary);
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $this->clearRedisQueue();
        DB::table('notification_distributions')->where('id', $retry['distribution_id'])->update([
            'next_attempt_at' => now()->subSecond(),
            'dispatch_reserved_until' => now()->subSecond(),
        ]);

        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['dispatched']);
        $this->assertSame(1, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(1, $this->mailEnvironment('127.0.0.1', $mailpitPort, 10));
        $this->assertSame(0, $workers[0]['exit_code'], json_encode($workers[0]));
        $this->assertSame(1, $workers[0]['processed_jobs']);
        $this->mailpit->waitForCount(1);

        $retryDistribution = NotificationDistribution::query()->findOrFail($retry['distribution_id']);
        $uncertainDistribution = NotificationDistribution::query()->findOrFail($uncertain['distribution_id']);
        $this->assertSame('succeeded', $retryDistribution->status->value);
        $this->assertSame(2, $retryDistribution->attempt_count);
        $this->assertSame(
            2,
            DB::table('notification_attempts')->where('distribution_id', $retry['distribution_id'])->count(),
        );
        $this->assertSame('uncertain', $uncertainDistribution->status->value);
        $this->assertSame(1, $uncertainDistribution->attempt_count);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, $this->queueDelayedSize());

        $secondMaintenance = $this->runMaintenance(10);
        $this->assertSame(0, $secondMaintenance['dispatched']);
        $this->assertSame(1, $this->mailpit->count());

        $this->reportInfrastructure(
            'E-34',
            [
                'requests' => 2,
                'jobs_published' => 1,
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'maintenance_dispatches' => $maintenance['dispatched'],
                'retry_attempts' => 2,
                'uncertain_attempts' => 1,
            ],
            [
                'retry_pending_resumed_after_smtp_restoration' => true,
                'uncertain_state_was_not_retried' => true,
                'no_duplicate_message_sent' => $this->mailpit->count() === 1,
            ],
        );
    }

    public function test_e35_worker_killed_during_execution_is_reconciled_after_stale_detection(): void
    {
        $server = $this->startSmtpServer('timeout', ['delay_ms' => 4_000]);
        $host = '127.0.0.1';
        $port = $server->port();
        $this->configureMail($host, $port, 10);
        $result = $this->dispatchEmail();
        $distributionId = $result->distributions[0]->distributionId;

        $workers = $this->startQueueWorkers(1, $this->mailEnvironment($host, $port, 10), 30, 60);

        $this->waitUntil(static function () use ($distributionId): bool {
            $distribution = DB::table('notification_distributions')->where('id', $distributionId)->first();
            $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();

            return is_object($distribution)
                && ($distribution->status ?? null) === 'processing'
                && is_object($attempt)
                && $attempt->execution_started_at !== null;
        }, 8.0, 'Le worker n’a pas marqué le début d’exécution avant l’arrêt.');

        $workers[0]->terminate('worker_killed_during_execution');
        $terminated = $this->collectQueueWorkers($workers)[0];
        $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();
        $this->assertNotNull($attempt);
        $this->assertSame('processing', NotificationDistribution::query()->findOrFail($distributionId)->status->value);
        $this->assertNotNull($attempt->execution_started_at);
        $this->assertNull($attempt->result);

        $this->markAttemptStale($distributionId, (string) $attempt->id);
        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['reconciled']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = DB::table('notification_attempts')->where('id', $attempt->id)->first();
        $reconciliation = DB::table('notification_reconciliations')->where('attempt_id', $attempt->id)->first();
        $this->assertSame('uncertain', $distribution->status->value);
        $this->assertNull($distribution->claim_token);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertNull($distribution->processed_at);
        $this->assertSame('completed', $attempt->status);
        $this->assertSame('uncertain', $attempt->result);
        $this->assertSame('uncertain', $attempt->failure_category);
        $this->assertNotNull($reconciliation);
        $this->assertSame('unresolved', $reconciliation->decision);
        $this->assertSame(0, $server->count());
        $this->assertSame(0, DB::table('notifications')->count());

        $secondMaintenance = $this->runMaintenance(10);
        $this->assertSame(0, $secondMaintenance['dispatched']);
        $this->assertSame(0, $server->count());
        $this->assertSame(1, DB::table('notification_attempts')->where('distribution_id', $distributionId)->count());

        $this->reportInfrastructure(
            'E-35',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'workers' => 1,
                'worker_exit_code_after_kill' => $terminated['exit_code'],
                'accepted_messages' => $server->count(),
                'reconciliations' => 1,
                'final_status' => $distribution->status->value,
                'attempt_result' => $attempt->result,
            ],
            [
                'worker_was_killed_after_execution_marker' => true,
                'stale_maintenance_reconciled_as_uncertain' => true,
                'no_fake_success_or_automatic_resend' => $server->count() === 0,
                'sql_attempt_and_distribution_are_coherent' => true,
            ],
        );
    }

    public function test_e36_sql_unavailable_during_worker_never_persists_fake_success(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $fixture = $this->createEmailDistributionFixture();
        $distributionId = $fixture['distribution_id'];
        $workerId = 'sql-failure-worker';
        $worker = $this->launchInfrastructureWorker(
            'E-36',
            $workerId,
            'email_execute_then_finalize_with_sql_failure',
            ['distribution_id' => $distributionId],
            $this->mailEnvironment('127.0.0.1', $mailpitPort, 10),
        );
        $process = $worker['process'];
        $result = $this->collectInfrastructureWorker($process, 30);
        $this->assertSame(0, $result->exitCode);
        $this->assertSame('finalization_failed_connection_restored', $result->result);
        $this->assertTrue($result->data['connection_restored'] ?? false);

        $this->mailpit->waitForCount(1);
        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();
        $this->assertSame('processing', $distribution->status->value);
        $this->assertNotNull($distribution->claim_token);
        $this->assertNotNull($attempt);
        $this->assertSame('processing', $attempt->status);
        $this->assertNull($attempt->result);

        $this->markAttemptStale($distributionId, (string) $attempt->id);
        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['reconciled']);

        $distribution->refresh();
        $attempt = DB::table('notification_attempts')->where('id', $attempt->id)->first();
        $this->assertSame('uncertain', $distribution->status->value);
        $this->assertNull($distribution->claim_token);
        $this->assertSame('completed', $attempt->status);
        $this->assertSame('uncertain', $attempt->result);
        $this->assertSame('uncertain', $attempt->failure_category);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, DB::table('notifications')->count());

        $secondMaintenance = $this->runMaintenance(10);
        $this->assertSame(0, $secondMaintenance['dispatched']);
        $this->assertSame(1, $this->mailpit->count());

        $this->reportInfrastructure(
            'E-36',
            [
                'requests' => 1,
                'jobs_published_by_fixture' => 0,
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'finalization_failed' => true,
                'reconciliations' => 1,
                'final_status' => $distribution->status->value,
                'attempt_result' => $attempt->result,
            ],
            [
                'sql_failure_was_injected_during_finalization' => true,
                'no_success_was_persisted_after_external_send' => true,
                'reconciliation_marked_uncertain_without_automatic_resend' => true,
                'accepted_message_count_remained_one' => $this->mailpit->count() === 1,
            ],
        );
    }

    public function test_e37_redis_and_worker_interrupted_together_recover_persistent_state(): void
    {
        $server = $this->startSmtpServer('timeout', ['delay_ms' => 5_000]);
        $host = '127.0.0.1';
        $port = $server->port();
        $this->configureMail($host, $port, 10);
        $email = $this->dispatchEmail();
        $emailDistributionId = $email->distributions[0]->distributionId;
        $internal = $this->dispatchInternal();
        $internalDistributionId = $internal->distributions[0]->distributionId;
        $this->assertSame(2, $this->queuePendingSize());

        $workers = $this->startQueueWorkers(1, $this->mailEnvironment($host, $port, 10), 30, 60);

        $this->waitUntil(static function () use ($emailDistributionId): bool {
            $distribution = DB::table('notification_distributions')->where('id', $emailDistributionId)->first();
            $attempt = DB::table('notification_attempts')->where('distribution_id', $emailDistributionId)->first();

            return is_object($distribution)
                && ($distribution->status ?? null) === 'processing'
                && is_object($attempt)
                && $attempt->execution_started_at !== null;
        }, 8.0, 'Le worker n’a pas consommé la distribution e-mail avant l’interruption combinée.');

        $this->assertSame(
            'planned',
            NotificationDistribution::query()->findOrFail($internalDistributionId)->status->value,
        );

        $this->redisControl->stop();
        $workers[0]->terminate('worker_interrupted_with_redis');
        $terminated = $this->collectQueueWorkers($workers)[0];

        try {
            $this->assertFalse($this->redisControl->isAvailable());
        } finally {
            $this->redisControl->start();
        }

        $this->clearRedisQueue();
        $emailDistribution = NotificationDistribution::query()->findOrFail($emailDistributionId);
        $attempt = DB::table('notification_attempts')->where('distribution_id', $emailDistributionId)->first();
        $this->assertNotNull($attempt);
        $this->markAttemptStale($emailDistributionId, (string) $attempt->id);
        DB::table('notification_distributions')->where('id', $internalDistributionId)->update([
            'dispatch_reserved_until' => now()->subSecond(),
        ]);

        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['reconciled']);
        $this->assertSame(1, $maintenance['dispatched']);
        $this->assertSame(1, $this->queuePendingSize());

        $recoveryWorkers = $this->runQueueWorkers(1);
        $this->assertSame(0, $recoveryWorkers[0]['exit_code'], json_encode($recoveryWorkers[0]));
        $this->assertSame(1, $recoveryWorkers[0]['processed_jobs']);

        $emailDistribution->refresh();
        $internalDistribution = NotificationDistribution::query()->findOrFail($internalDistributionId);
        $attempt = DB::table('notification_attempts')->where('id', $attempt->id)->first();
        $this->assertSame('uncertain', $emailDistribution->status->value);
        $this->assertSame('uncertain', $attempt->result);
        $this->assertSame('succeeded', $internalDistribution->status->value);
        $this->assertSame(1, $internalDistribution->attempt_count);
        $this->assertSame(1, DB::table('notification_attempts')->where('distribution_id', $internalDistributionId)->count());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame(0, $server->count());
        $this->assertSame(0, $this->queuePendingSize());

        $this->reportInfrastructure(
            'E-37',
            [
                'requests' => 2,
                'jobs_published' => 2,
                'workers' => 2,
                'worker_exit_code_after_kill' => $terminated['exit_code'],
                'reconciliations' => 1,
                'maintenance_dispatches' => $maintenance['dispatched'],
                'recovered_jobs_consumed' => $recoveryWorkers[0]['processed_jobs'],
                'accepted_messages' => $server->count(),
            ],
            [
                'combined_redis_and_worker_interruption_was_applied' => true,
                'processing_distribution_was_reconciled_without_resend' => true,
                'persisted_planned_distribution_was_redispatched_and_consumed' => true,
                'no_duplicate_notification_or_attempt' => true,
            ],
        );
    }

    public function test_e38_key_rotation_during_load_preserves_encryption_and_decryption(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $recipient = $this->createSyntheticRecipient('e38');
        $batchSize = 20;

        $this->configureTemporaryEncryption('A');
        $oldKeyId = (new NotificationKeyRing)->current()->id;
        $oldRequestIds = [];

        for ($index = 0; $index < $batchSize; $index++) {
            $registered = $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                idempotencyKey: 'e38-old-'.Str::uuid(),
                title: 'Rotation ancienne clé E-38',
            ));
            $oldRequestIds[] = $registered->requestId;
        }

        $this->configureTemporaryEncryption('B', ['A']);
        $newKeyId = (new NotificationKeyRing)->current()->id;
        $newRequestIds = [];

        for ($index = 0; $index < $batchSize; $index++) {
            $registered = $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                idempotencyKey: 'e38-new-'.Str::uuid(),
                title: 'Rotation nouvelle clé E-38',
            ));
            $newRequestIds[] = $registered->requestId;
        }

        $this->assertNotSame($oldKeyId, $newKeyId);
        $this->assertSame($batchSize, DB::table('notification_requests')->whereIn('id', $oldRequestIds)->where('key_id', $oldKeyId)->count());
        $this->assertSame($batchSize, DB::table('notification_requests')->whereIn('id', $newRequestIds)->where('key_id', $newKeyId)->count());
        $this->assertSame(2 * $batchSize, $this->queuePendingSize());

        $environment = array_merge(
            $this->mailEnvironment('127.0.0.1', $mailpitPort, 10),
            [
                'APP_KEY' => InfrastructureEnvironment::testAppKey('B'),
                'APP_PREVIOUS_KEYS' => InfrastructureEnvironment::testAppKey('A'),
            ],
        );
        $workers = $this->runQueueWorkers(4, $environment, 300, 60);
        $processed = array_sum(array_column($workers, 'processed_jobs'));
        $this->assertSame(2 * $batchSize, $processed);
        $this->assertSame(0, array_sum(array_column($workers, 'failed_jobs')));
        $this->assertSame(0, array_sum(array_column($workers, 'exception_count')));
        $this->mailpit->waitForCount(2 * $batchSize, 10.0);

        $this->assertSame(2 * $batchSize, DB::table('notification_distributions')->where('status', 'succeeded')->count());
        $this->assertSame(2 * $batchSize, DB::table('notification_attempts')->where('status', 'completed')->where('result', 'succeeded')->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(2 * $batchSize, $this->mailpit->count());

        $cipher = app(NotificationPayloadCipher::class);
        $requests = DB::table('notification_requests')->get();

        foreach ($requests as $request) {
            $this->assertStringNotContainsString('Rotation ', (string) $request->content_payload);
            $payload = $cipher->decrypt((string) $request->content_payload);
            $this->assertStringContainsString('E-38', (string) ($payload['title'] ?? ''));
            $this->assertNotNull((new NotificationKeyRing)->findById((string) $request->key_id));
        }

        $this->reportInfrastructure(
            'E-38',
            [
                'requests' => 2 * $batchSize,
                'jobs_published' => 2 * $batchSize,
                'jobs_consumed' => $processed,
                'workers' => 4,
                'accepted_messages' => $this->mailpit->count(),
                'old_key_requests' => $batchSize,
                'new_key_requests' => $batchSize,
                'old_key_id_differs' => true,
                'historical_payloads_decrypted' => 2 * $batchSize,
            ],
            [
                'rotation_happened_between_load_batches' => true,
                'workers_decrypted_old_and_new_payloads' => true,
                'all_distributions_and_attempts_succeeded' => true,
                'accepted_message_count_matches_requests' => $this->mailpit->count() === 2 * $batchSize,
            ],
        );
    }

    public function test_e39_saturated_queue_during_mass_dispatch_recovers_without_silent_loss(): void
    {
        $total = 100;
        $recipient = $this->createSyntheticRecipient('e39');
        $distributionIds = [];

        for ($index = 0; $index < $total; $index++) {
            $result = $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
                idempotencyKey: 'e39-'.Str::uuid(),
            ));
            $distributionIds[] = $result->distributions[0]->distributionId;
        }

        $this->assertSame($total, $this->queuePendingSize());
        $this->assertSame($total, DB::table('notification_distributions')->where('status', 'planned')->count());
        $this->assertSame($total, DB::table('notification_distributions')->where('dispatch_count', 1)->count());

        $this->clearRedisQueue();
        $this->assertSame(0, $this->queuePendingSize());
        DB::table('notification_distributions')->whereIn('id', $distributionIds)->update([
            'dispatch_reserved_until' => now()->subSecond(),
        ]);

        $maintenance = $this->runMaintenance(200);
        $this->assertSame($total, $maintenance['dispatched']);
        $this->assertSame($total, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(1, [], 600, 60);
        $this->assertSame(0, $workers[0]['exit_code'], json_encode($workers[0]));
        $this->assertSame($total, $workers[0]['processed_jobs']);
        $this->assertSame(0, $workers[0]['failed_jobs']);

        $this->assertSame($total, DB::table('notification_distributions')->where('status', 'succeeded')->count());
        $this->assertSame($total, DB::table('notification_distributions')->where('dispatch_count', 2)->count());
        $this->assertSame($total, DB::table('notification_attempts')->count());
        $this->assertSame($total, DB::table('notifications')->count());
        $this->assertSame(0, $this->queuePendingSize());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->reportInfrastructure(
            'E-39',
            [
                'requests' => $total,
                'jobs_published_before_incident' => $total,
                'queue_jobs_lost_by_incident' => $total,
                'maintenance_dispatches' => $maintenance['dispatched'],
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'distributions_succeeded' => $total,
                'no_silent_loss' => true,
            ],
            [
                'mass_dispatch_was_observable_in_real_redis' => true,
                'sql_reservations_remained_coherent' => true,
                'maintenance_recovered_all_lost_jobs' => true,
                'all_recovered_jobs_were_consumed_once' => true,
            ],
        );
    }

    public function test_e40_workers_and_maintenance_simultaneous_preserve_sql_invariants(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        config()->set('notifications.reconciliation.stale_after_seconds', 30);
        $stale = $this->createStaleProcessingEmailFixture();
        $staleDistributionId = $stale['distribution_id'];
        $total = 40;
        $recipient = $this->createSyntheticRecipient('e40');
        $distributionIds = [];

        for ($index = 0; $index < $total; $index++) {
            $result = $this->dispatch($this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                idempotencyKey: 'e40-'.Str::uuid(),
            ));
            $distributionIds[] = $result->distributions[0]->distributionId;
        }

        $this->assertSame($total, $this->queuePendingSize());
        $workers = $this->startQueueWorkers(4, $this->mailEnvironment('127.0.0.1', $mailpitPort, 10), 300, 60);
        $maintenanceCalls = 0;
        $aggregate = ['expired' => 0, 'reconciled' => 0, 'dispatched' => 0];
        $deadline = microtime(true) + 120.0;

        do {
            $cycle = $this->runMaintenance(200);
            $maintenanceCalls++;

            foreach ($aggregate as $key => $value) {
                $aggregate[$key] = $value + $cycle[$key];
            }

            if (microtime(true) >= $deadline) {
                $this->fail('Le scénario E-40 a dépassé son délai maximal.');
            }

            usleep(30_000);
        } while (array_filter($workers, static fn ($worker): bool => $worker->isRunning()) !== []);

        $results = $this->collectQueueWorkers($workers);
        $processed = array_sum(array_column($results, 'processed_jobs'));
        $this->assertSame($total, $processed);
        $this->assertSame(0, array_sum(array_column($results, 'failed_jobs')));
        $this->assertSame(0, array_sum(array_column($results, 'exception_count')));
        $this->assertGreaterThanOrEqual(1, $maintenanceCalls);
        $this->assertSame(1, $aggregate['reconciled']);
        $this->assertSame(0, $aggregate['dispatched']);
        $this->mailpit->waitForCount($total, 10.0);

        $this->assertSame($total, DB::table('notification_distributions')->whereIn('id', $distributionIds)->where('status', 'succeeded')->count());
        $this->assertSame($total, DB::table('notification_attempts')->whereIn('distribution_id', $distributionIds)->where('status', 'completed')->where('result', 'succeeded')->count());
        $staleDistribution = NotificationDistribution::query()->findOrFail($staleDistributionId);
        $this->assertSame('uncertain', $staleDistribution->status->value);
        $this->assertSame(1, DB::table('notification_reconciliations')->where('distribution_id', $staleDistributionId)->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame($total, $this->mailpit->count());
        $this->assertSame(0, $this->queuePendingSize());

        $this->reportInfrastructure(
            'E-40',
            [
                'requests' => $total + 1,
                'live_requests' => $total,
                'jobs_published' => $total,
                'jobs_consumed' => $processed,
                'workers' => 4,
                'accepted_messages' => $this->mailpit->count(),
                'maintenance_cycles' => $maintenanceCalls,
                'reconciliations' => $aggregate['reconciled'],
                'stale_final_status' => $staleDistribution->status->value,
                'live_succeeded' => $total,
            ],
            [
                'maintenance_ran_while_real_workers_processed_jobs' => $maintenanceCalls >= 1,
                'stale_distribution_reconciled_without_resend' => $aggregate['reconciled'] === 1,
                'all_live_distributions_succeeded_once' => true,
                'accepted_message_count_excludes_stale_fixture' => $this->mailpit->count() === $total,
            ],
        );
    }

    /**
     * @return array{
     *     distribution_id: string,
     *     distribution: NotificationDistribution,
     *     attempt: object,
     *     worker: array<string, mixed>
     * }
     */
    private function attemptEmailThroughQueue(string $host, int $port, int $timeoutSeconds): array
    {
        $this->configureMail($host, $port, $timeoutSeconds);
        $result = $this->dispatchEmail();
        $distributionId = $result->distributions[0]->distributionId;
        $workers = $this->runQueueWorkers(1, $this->mailEnvironment($host, $port, $timeoutSeconds));
        $worker = $workers[0];
        $this->assertSame(0, $worker['exit_code'], json_encode($worker));
        $this->assertSame(1, $worker['processed_jobs']);
        $this->assertSame(0, $worker['failed_jobs']);
        $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();
        $this->assertNotNull($attempt);

        return [
            'distribution_id' => $distributionId,
            'distribution' => NotificationDistribution::query()->findOrFail($distributionId),
            'attempt' => $attempt,
            'worker' => $worker,
        ];
    }
}
