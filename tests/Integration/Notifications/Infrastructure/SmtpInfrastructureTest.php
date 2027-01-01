<?php

namespace Tests\Integration\Notifications\Infrastructure;

use App\Shared\Notifications\Models\NotificationDistribution;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Infrastructure\InfrastructureEnvironment;
use Tests\Support\Infrastructure\ProgrammableSmtpServer;

final class SmtpInfrastructureTest extends NotificationInfrastructureTestCase
{
    public function test_e11_real_smtp_message_is_accepted_by_mailpit_and_sql_finalized(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $result = $this->dispatchEmail();
        $distributionId = $result->distributions[0]->distributionId;
        $this->assertSame(1, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(1, $this->mailEnvironment('127.0.0.1', $mailpitPort, 10));
        $this->assertSame(0, $workers[0]['exit_code']);
        $this->assertSame(1, $workers[0]['processed_jobs']);
        $this->assertSame(0, $workers[0]['failed_jobs']);
        $this->mailpit->waitForCount(1);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();
        $messages = $this->mailpit->messageSummaries();
        $mailpitMessageId = (string) ($messages[0]['ID'] ?? '');
        $detail = $this->mailpit->message($mailpitMessageId);
        $headerMessageId = $this->messageIdFromMailpit($detail);

        $this->assertSame('succeeded', $distribution->status->value);
        $this->assertNotNull($distribution->processed_at);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNotNull($attempt);
        $this->assertSame('completed', $attempt->status);
        $this->assertSame('succeeded', $attempt->result);
        $this->assertNotNull($attempt->provider_reference);
        $this->assertSame($mailpitMessageId, $attempt->provider_reference);
        $this->assertSame('notification-'.$attempt->id.'@example.test', $headerMessageId);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, $this->queuePendingSize());

        $this->reportInfrastructure(
            'E-11',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'mailpit_version' => $this->mailpitVersion,
                'provider_reference_present' => true,
            ],
            [
                'message_was_really_accepted_by_mailpit' => $this->mailpit->count() === 1,
                'distribution_and_attempt_succeeded' => true,
                'provider_reference_matches_received_message_id' => true,
            ],
        );
    }

    public function test_e12_smtp_4xx_is_temporary_retry_pending_with_persistent_next_attempt(): void
    {
        $server = $this->startSmtpServer('temporary', ['code' => 451, 'fail_stage' => 'rcpt']);
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $server->port(), 10);

        $this->assertSame(0, $server->count());
        $this->assertSame('retry_pending', $result['distribution']->status->value);
        $this->assertSame(1, $result['distribution']->attempt_count);
        $this->assertNotNull($result['distribution']->next_attempt_at);
        $this->assertNull($result['distribution']->processed_at);
        $this->assertNull($result['distribution']->claim_token);
        $this->assertSame('completed', $result['attempt']->status);
        $this->assertSame('failed', $result['attempt']->result);
        $this->assertSame('temporary', $result['attempt']->failure_category);
        $this->assertSame('smtp_temporary_451', $result['attempt']->result_code);
        $this->assertSame(1, $this->queueDelayedSize());

        $this->reportInfrastructure(
            'E-12',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => 0,
                'failure_category' => $result['attempt']->failure_category,
                'result_code' => $result['attempt']->result_code,
                'delayed_jobs' => $this->queueDelayedSize(),
                'next_attempt_at_present' => true,
            ],
            [
                'smtp_4xx_classified_temporary' => true,
                'retry_scheduled_with_persistent_due_date' => true,
                'no_message_accepted' => true,
            ],
        );
    }

    public function test_e13_smtp_5xx_is_definitive_without_automatic_retry(): void
    {
        $server = $this->startSmtpServer('permanent', ['code' => 550, 'fail_stage' => 'rcpt']);
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $server->port(), 10);

        $this->assertSame(0, $server->count());
        $this->assertSame('definitive_failed', $result['distribution']->status->value);
        $this->assertSame(1, $result['distribution']->attempt_count);
        $this->assertNull($result['distribution']->next_attempt_at);
        $this->assertNotNull($result['distribution']->processed_at);
        $this->assertSame('completed', $result['attempt']->status);
        $this->assertSame('failed', $result['attempt']->result);
        $this->assertSame('definitive', $result['attempt']->failure_category);
        $this->assertSame('smtp_permanent_550', $result['attempt']->result_code);
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, $this->queuePendingSize());

        $this->reportInfrastructure(
            'E-13',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => 0,
                'failure_category' => $result['attempt']->failure_category,
                'result_code' => $result['attempt']->result_code,
            ],
            [
                'smtp_5xx_classified_definitive' => true,
                'distribution_terminal_without_retry' => true,
                'no_message_accepted' => true,
            ],
        );
    }

    public function test_e14_connection_refused_before_send_is_classified_uncertain_without_retry(): void
    {
        $port = ProgrammableSmtpServer::findFreePort();
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $port, 5);

        $this->assertSame('uncertain', $result['distribution']->status->value);
        $this->assertSame(1, $result['distribution']->attempt_count);
        $this->assertNull($result['distribution']->next_attempt_at);
        $this->assertNull($result['distribution']->processed_at);
        $this->assertSame('uncertain', $result['attempt']->failure_category);
        $this->assertSame('transport_ambiguous', $result['attempt']->result_code);
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, $this->queuePendingSize());

        $this->reportInfrastructure(
            'E-14',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => 0,
                'failure_category' => $result['attempt']->failure_category,
                'result_code' => $result['attempt']->result_code,
            ],
            [
                'transport_exception_classified_actual_uncertain' => true,
                'distribution_not_retried_automatically' => true,
                'no_send_confirmation_was_claimed' => true,
            ],
        );
    }

    public function test_e15_smtp_timeout_is_uncertain_and_not_retried_automatically(): void
    {
        $server = $this->startSmtpServer('timeout', ['delay_ms' => 2200]);
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $server->port(), 1);

        $this->assertSame('uncertain', $result['distribution']->status->value);
        $this->assertNull($result['distribution']->next_attempt_at);
        $this->assertSame('completed', $result['attempt']->status);
        $this->assertSame('uncertain', $result['attempt']->result);
        $this->assertSame('uncertain', $result['attempt']->failure_category);
        $this->assertSame('transport_ambiguous', $result['attempt']->result_code);
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, $server->count());
        $this->assertGreaterThanOrEqual(900, $result['worker']['duration_ms']);

        $this->reportInfrastructure(
            'E-15',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'mail_timeout_seconds' => 1,
                'worker_duration_ms' => $result['worker']['duration_ms'],
                'failure_category' => $result['attempt']->failure_category,
                'result_code' => $result['attempt']->result_code,
            ],
            [
                'smtp_timeout_occurred' => true,
                'timeout_classified_uncertain' => true,
                'no_automatic_retry_for_uncertain' => true,
            ],
        );
    }

    public function test_e16_connection_cut_during_transmission_is_uncertain(): void
    {
        $server = $this->startSmtpServer('disconnect_during_data');
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $server->port(), 5);

        $this->assertSame('uncertain', $result['distribution']->status->value);
        $this->assertSame('uncertain', $result['attempt']->failure_category);
        $this->assertSame('transport_ambiguous', $result['attempt']->result_code);
        $this->assertNull($result['distribution']->next_attempt_at);
        $this->assertSame(0, $this->queueDelayedSize());
        $this->assertSame(0, $server->count());

        $this->reportInfrastructure(
            'E-16',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => $server->count(),
                'failure_category' => $result['attempt']->failure_category,
                'result_code' => $result['attempt']->result_code,
            ],
            [
                'connection_cut_during_transmission_produced_uncertain' => true,
                'no_false_success_persisted' => true,
                'no_automatic_retry' => true,
            ],
        );
    }

    public function test_e17_acceptance_followed_by_response_loss_is_uncertain_and_never_resent(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $server = $this->startSmtpServer('accept_then_disconnect', [
            'relay_host' => '127.0.0.1',
            'relay_port' => $mailpitPort,
        ]);
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $server->port(), 5);

        $server->waitForCount(1);
        $this->mailpit->waitForCount(1);
        $this->assertSame(1, $server->count());
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame('uncertain', $result['distribution']->status->value);
        $this->assertSame('uncertain', $result['attempt']->failure_category);
        $this->assertSame('transport_ambiguous', $result['attempt']->result_code);
        $this->assertNull($result['distribution']->next_attempt_at);
        $this->assertSame(0, $this->queueDelayedSize());

        $maintenance = $this->runMaintenance(10);
        $this->assertSame(0, $maintenance['dispatched']);
        $this->assertSame(1, $server->count());
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame('uncertain', NotificationDistribution::query()->findOrFail($result['distribution_id'])->status->value);

        $this->reportInfrastructure(
            'E-17',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'test_server_accepted_messages' => $server->count(),
                'accepted_messages_source' => 'mailpit',
                'maintenance_dispatches' => $maintenance['dispatched'],
                'failure_category' => $result['attempt']->failure_category,
                'result_code' => $result['attempt']->result_code,
            ],
            [
                'message_was_actually_accepted_by_mailpit' => $this->mailpit->count() === 1,
                'uncertain_distribution_persisted' => true,
                'no_automatic_resent_message' => $this->mailpit->count() === 1 && $server->count() === 1,
            ],
        );
    }

    public function test_e18_worker_killed_after_mailpit_acceptance_is_reconciled_uncertain_without_resent_mail(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $fixture = $this->createEmailDistributionFixture();
        $distributionId = $fixture['distribution_id'];
        $workerId = 'smtp-accept-paused';
        $pauseGate = 'smtp-accept-paused-gate';
        $worker = $this->launchInfrastructureWorker(
            'E-18',
            $workerId,
            'email_execute_pause_then_finalize',
            ['distribution_id' => $distributionId, 'pause_gate' => $pauseGate],
            $this->mailEnvironment('127.0.0.1', $mailpitPort, 10),
        );
        $context = $worker['context'];
        $process = $worker['process'];

        $this->awaitWorkerGate(
            $context,
            $pauseGate,
            [$workerId],
            20,
            static function () use ($process): void {
                if ($process->isTerminated()) {
                    throw new RuntimeException('Worker E terminé avant la pause : '.json_encode($process->collect()->toReport()));
                }
            },
        );
        $this->mailpit->waitForCount(1);
        $attemptId = (string) DB::table('notification_attempts')
            ->where('distribution_id', $distributionId)
            ->where('status', 'processing')
            ->value('id');
        $this->assertNotSame('', $attemptId);
        $this->markAttemptStale($distributionId, $attemptId);
        $killed = $process->terminate('worker_killed_after_smtp_acceptance');
        $this->assertNotSame(0, $killed->exitCode);

        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['reconciled']);
        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
        $reconciliation = DB::table('notification_reconciliations')->where('attempt_id', $attemptId)->first();
        $this->assertSame('uncertain', $distribution->status->value);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertSame('completed', $attempt->status);
        $this->assertSame('uncertain', $attempt->result);
        $this->assertSame('uncertain', $attempt->failure_category);
        $this->assertSame('unresolved', $reconciliation->decision);
        $this->assertSame('uncertain', $reconciliation->after_status);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $secondMaintenance = $this->runMaintenance(10);
        $this->assertSame(0, $secondMaintenance['dispatched']);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(1, DB::table('notification_attempts')->where('distribution_id', $distributionId)->count());

        $this->reportInfrastructure(
            'E-18',
            [
                'requests' => 1,
                'jobs_published_by_fixture' => 0,
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'reconciliations' => 1,
                'final_status' => $distribution->status->value,
                'attempt_result' => $attempt->result,
                'mailpit_version' => $this->mailpitVersion,
            ],
            [
                'message_was_accepted_by_mailpit_before_kill' => true,
                'stale_reconciliation_marked_distribution_uncertain' => true,
                'no_automatic_resent_message' => $this->mailpit->count() === 1,
            ],
        );
    }

    public function test_e19_fencing_rejects_old_smtp_worker_finalization_without_erasing_external_effect(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $fixture = $this->createEmailDistributionFixture();
        $distributionId = $fixture['distribution_id'];
        $workerId = 'smtp-fenced-worker';
        $pauseGate = 'smtp-fenced-pause';
        $worker = $this->launchInfrastructureWorker(
            'E-19',
            $workerId,
            'email_execute_pause_then_finalize',
            ['distribution_id' => $distributionId, 'pause_gate' => $pauseGate],
            $this->mailEnvironment('127.0.0.1', $mailpitPort, 10),
        );
        $context = $worker['context'];
        $process = $worker['process'];

        $this->awaitWorkerGate(
            $context,
            $pauseGate,
            [$workerId],
            20,
            static function () use ($process): void {
                if ($process->isTerminated()) {
                    throw new RuntimeException('Worker E terminé avant la pause : '.json_encode($process->collect()->toReport()));
                }
            },
        );
        $this->mailpit->waitForCount(1);
        $attemptId = (string) DB::table('notification_attempts')
            ->where('distribution_id', $distributionId)
            ->where('status', 'processing')
            ->value('id');
        $this->assertNotSame('', $attemptId);
        $this->markAttemptStale($distributionId, $attemptId);

        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['reconciled']);
        $this->releaseWorkerGate($context, $pauseGate);
        $result = $this->collectInfrastructureWorker($process);
        $this->assertSame(0, $result->exitCode);
        $this->assertSame('fenced', $result->result);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = DB::table('notification_attempts')->where('id', $attemptId)->first();
        $this->assertSame('uncertain', $distribution->status->value);
        $this->assertNull($distribution->claim_token);
        $this->assertSame('completed', $attempt->status);
        $this->assertSame('uncertain', $attempt->result);
        $this->assertNull($attempt->provider_reference);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, DB::table('notifications')->count());

        $this->reportInfrastructure(
            'E-19',
            [
                'requests' => 1,
                'jobs_published_by_fixture' => 0,
                'workers' => 1,
                'accepted_messages' => $this->mailpit->count(),
                'old_finalization_result' => $result->result,
                'final_status' => $distribution->status->value,
                'attempt_result' => $attempt->result,
            ],
            [
                'old_worker_sql_finalization_was_fenced' => $result->result === 'fenced',
                'message_remains_accepted_in_test_server' => $this->mailpit->count() === 1,
                'sql_cannot_undo_external_smtp_effect' => true,
            ],
        );
    }

    public function test_e20_restored_smtp_resumes_only_allowed_retry_pending_state(): void
    {
        $temporary = $this->startSmtpServer('temporary', ['code' => 451, 'fail_stage' => 'rcpt']);
        $retry = $this->attemptEmailThroughQueue('127.0.0.1', $temporary->port(), 10);
        $this->assertSame('retry_pending', $retry['distribution']->status->value);
        $this->stopSmtpServer($temporary);

        $unavailablePort = ProgrammableSmtpServer::findFreePort();
        $uncertain = $this->attemptEmailThroughQueue('127.0.0.1', $unavailablePort, 3);
        $this->assertSame('uncertain', $uncertain['distribution']->status->value);
        $this->assertSame('transport_ambiguous', $uncertain['attempt']->result_code);

        $this->clearRedisQueue();
        DB::table('notification_distributions')->where('id', $retry['distribution_id'])->update([
            'next_attempt_at' => now()->subSecond(),
            'dispatch_reserved_until' => now()->subSecond(),
        ]);
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $maintenance = $this->runMaintenance(10);
        $this->assertSame(1, $maintenance['dispatched']);
        $this->assertSame(1, $this->queuePendingSize());

        $workers = $this->runQueueWorkers(1, $this->mailEnvironment('127.0.0.1', $mailpitPort, 10));
        $this->assertSame(1, $workers[0]['processed_jobs']);
        $this->mailpit->waitForCount(1);

        $retryDistribution = NotificationDistribution::query()->findOrFail($retry['distribution_id']);
        $uncertainDistribution = NotificationDistribution::query()->findOrFail($uncertain['distribution_id']);
        $this->assertSame('succeeded', $retryDistribution->status->value);
        $this->assertSame(2, $retryDistribution->attempt_count);
        $this->assertSame(2, DB::table('notification_attempts')->where('distribution_id', $retry['distribution_id'])->count());
        $this->assertSame('uncertain', $uncertainDistribution->status->value);
        $this->assertSame(1, $uncertainDistribution->attempt_count);
        $this->assertSame(1, $this->mailpit->count());
        $this->assertSame(0, $this->queueDelayedSize());

        $this->reportInfrastructure(
            'E-20',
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
                'uncertain_was_not_resent' => true,
            ],
        );
    }

    public function test_e21_provider_reference_comes_from_actual_received_message_id(): void
    {
        $mailpitPort = InfrastructureEnvironment::mailpitSmtpPort();
        $this->configureMail('127.0.0.1', $mailpitPort, 10);
        $result = $this->dispatchEmail();
        $distributionId = $result->distributions[0]->distributionId;
        $workers = $this->runQueueWorkers(1, $this->mailEnvironment('127.0.0.1', $mailpitPort, 10));
        $this->assertSame(0, $workers[0]['exit_code']);
        $this->mailpit->waitForCount(1);

        $attempt = DB::table('notification_attempts')->where('distribution_id', $distributionId)->first();
        $summaries = $this->mailpit->messageSummaries();
        $mailpitMessageId = (string) ($summaries[0]['ID'] ?? '');
        $detail = $this->mailpit->message($mailpitMessageId);
        $headerMessageId = $this->messageIdFromMailpit($detail);

        $this->assertNotNull($attempt->provider_reference);
        $this->assertSame($mailpitMessageId, $attempt->provider_reference);
        $this->assertSame('notification-'.$attempt->id.'@example.test', $headerMessageId);
        $this->assertStringNotContainsString('corrupted', (string) $attempt->provider_reference);

        $this->reportInfrastructure(
            'E-21',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $workers[0]['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => 1,
                'provider_reference_present' => true,
            ],
            [
                'provider_reference_matches_mailpit_message_id' => true,
                'no_synthetic_reference_invented' => true,
            ],
        );
    }

    public function test_e22_slow_smtp_respects_timeout_and_observes_real_delay(): void
    {
        $delayMs = 600;
        $server = $this->startSmtpServer('accept', ['final_delay_ms' => $delayMs]);
        $result = $this->attemptEmailThroughQueue('127.0.0.1', $server->port(), 2);

        $this->assertSame('succeeded', $result['distribution']->status->value);
        $this->assertSame('succeeded', $result['attempt']->result);
        $this->assertSame(1, $server->count());
        $this->assertGreaterThanOrEqual($delayMs, $result['worker']['duration_ms']);
        $this->assertSame(2, (int) config('mail.mailers.smtp.timeout'));
        $this->assertSame(90, (int) config('queue.connections.redis.retry_after'));

        $this->reportInfrastructure(
            'E-22',
            [
                'requests' => 1,
                'jobs_published' => 1,
                'jobs_consumed' => $result['worker']['processed_jobs'],
                'workers' => 1,
                'accepted_messages' => $server->count(),
                'configured_mail_timeout_seconds' => 2,
                'configured_worker_timeout_seconds' => 60,
                'configured_retry_after_seconds' => (int) config('queue.connections.redis.retry_after'),
                'injected_delay_ms' => $delayMs,
                'worker_duration_ms' => $result['worker']['duration_ms'],
            ],
            [
                'slow_server_response_was_observed' => $result['worker']['duration_ms'] >= $delayMs,
                'slow_exchange_succeeded_within_configured_timeout' => true,
                'worker_timeout_remains_below_retry_after' => true,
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

    /**
     * @param  array<string, mixed>  $detail
     */
    private function messageIdFromMailpit(array $detail): ?string
    {
        $raw = $detail['MessageID'] ?? $detail['MessageId'] ?? null;

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return trim($raw, '<>');
    }
}
