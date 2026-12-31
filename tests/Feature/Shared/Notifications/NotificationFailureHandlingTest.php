<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

class NotificationFailureHandlingTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'app.previous_keys' => [],
        ]);
    }

    private function fakeMailChannel(Throwable $exception): void
    {
        $manager = $this->app->make(ChannelManager::class);
        $manager->extend('mail', static function () use ($exception): object {
            return new class($exception)
            {
                public function __construct(private readonly Throwable $exception) {}

                public function send(mixed $notifiable, Notification $notification): void
                {
                    throw $this->exception;
                }
            };
        });
    }

    public function test_structured_temporary_smtp_failure_schedules_persistent_retry_without_leaking_data(): void
    {
        $recipient = $this->createRecipient('temporary-failure@example.test');
        Queue::fake();
        Log::spy();
        $this->fakeMailChannel(new UnexpectedResponseException('smtp-secret-421', 421));

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            idempotencyKey: 'temporary-failure-key',
            title: 'Titre e-mail confidentiel',
            body: 'Corps e-mail confidentiel',
        ));

        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);
        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->claim_token);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertNull($distribution->processed_at);

        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Temporary, $attempt->failure_category);
        $this->assertSame('smtp_temporary_421', $attempt->result_code);
        $this->assertStringNotContainsString('smtp-secret', (string) $attempt->result_message);
        $this->assertStringNotContainsString('Titre e-mail confidentiel', (string) $attempt->result_message);
        $this->assertStringNotContainsString('temporary-failure@example.test', (string) $attempt->result_message);

        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
        $jobs = Queue::pushed(SendNotificationDistribution::class);
        $this->assertSame($distributionId, $jobs->last()->distributionId);
        $this->assertGreaterThan(0, (int) $jobs->last()->delay);

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_structured_permanent_smtp_failure_is_definitive_without_retry(): void
    {
        $recipient = $this->createRecipient('definitive-failure@example.test');
        Queue::fake();
        $this->fakeMailChannel(new UnexpectedResponseException('smtp-secret-550', 550));

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));

        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);
        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertNull($distribution->claim_token);
        $this->assertNotNull($distribution->processed_at);

        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Definitive, $attempt->failure_category);
        $this->assertSame('smtp_permanent_550', $attempt->result_code);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_ambiguous_transport_failure_remains_uncertain_without_automatic_retry(): void
    {
        $recipient = $this->createRecipient('ambiguous-failure@example.test');
        Queue::fake();
        $this->fakeMailChannel(new TransportException('transport-secret'));

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));

        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);
        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::Uncertain, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertNull($distribution->processed_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Uncertain, $attempt->failure_category);
        $this->assertSame('transport_ambiguous', $attempt->result_code);
        $this->assertStringNotContainsString('transport-secret', (string) $attempt->result_message);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        $this->app->call([$job, 'handle']);

        $this->assertDatabaseCount('notification_attempts', 1);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($distributionId)->status,
        );
    }

    public function test_recipient_resolution_failure_before_execution_is_retryable_internal_without_execution_marker(): void
    {
        $recipient = $this->createRecipient('resolution-failure@example.test');
        Queue::fake();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);

        Schema::rename('users', 'users_unavailable');

        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertNull($distribution->claim_token);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Internal, $attempt->failure_category);
        $this->assertSame('persistence_failure', $attempt->result_code);
        $this->assertNull($attempt->execution_started_at);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_missing_recipient_before_execution_is_definitive_without_marker(): void
    {
        $recipient = $this->createRecipient('deleted-recipient@example.test');
        Queue::fake();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);

        $recipient->delete();

        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->claim_token);
        $this->assertNotNull($distribution->processed_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Definitive, $attempt->failure_category);
        $this->assertSame('recipient_unavailable', $attempt->result_code);
        $this->assertNull($attempt->execution_started_at);
        $this->assertSame([], $this->sentMessages());
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_corrupted_encrypted_payload_is_a_nonretryable_internal_failure(): void
    {
        $recipient = $this->createRecipient('corrupted-payload@example.test');
        Queue::fake();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);

        $requestId = DB::table('notification_distributions')->where('id', $distributionId)->value('notification_request_id');
        DB::table('notification_requests')->where('id', $requestId)->update([
            'content_payload' => '{"format":"c2me-notification-payload","version":1,"ciphertext":"corrupted"}',
        ]);

        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertNotNull($distribution->processed_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Internal, $attempt->failure_category);
        $this->assertSame('payload_decryption_failed', $attempt->result_code);
        $this->assertNull($attempt->execution_started_at);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }
}
