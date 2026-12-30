<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class NotificationDistributionProcessingTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('v', 32)),
            'app.previous_keys' => [],
        ]);
    }

    public function test_successful_channel_execution_completes_attempt_and_distribution(): void
    {
        $recipient = $this->createRecipient('success-processing@example.test');

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: 'Succès technique',
            body: 'Contenu distribué',
        ));

        $distributionId = $result->distributions[0]->distributionId;
        $distribution = NotificationDistribution::query()
            ->with('attempts')
            ->findOrFail($distributionId);

        $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNotNull($distribution->last_attempt_at);
        $this->assertNotNull($distribution->processed_at);
        $this->assertCount(1, $distribution->attempts);

        $attempt = $distribution->attempts[0];
        $this->assertSame(1, $attempt->attempt_number);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Succeeded, $attempt->result);
        $this->assertNotNull($attempt->started_at);
        $this->assertNotNull($attempt->completed_at);
        $this->assertNull($attempt->result_code);
        $this->assertNull($attempt->result_message);

        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame('Succès technique', $notification->data['title']);
        $this->assertSame('Contenu distribué', $notification->data['body']);
    }

    public function test_channel_failure_completes_failed_attempt_and_moves_distribution_to_retry_pending_without_retry(): void
    {
        $recipient = $this->createRecipient('failure-processing@example.test');
        Queue::fake();
        Log::spy();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: 'Titre secret échec',
            body: 'Corps secret échec',
        ));

        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);
        $this->assertSame($distributionId, $job->distributionId);

        Schema::drop('notifications');

        try {
            $this->app->call([$job, 'handle']);
            $this->fail('Un échec du canal doit être signalé sans être masqué.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'L’exécution de la distribution de notification a échoué.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('Titre secret échec', $exception->getMessage());
            $this->assertStringNotContainsString('Corps secret échec', $exception->getMessage());
            $this->assertStringNotContainsString('failure-processing@example.test', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNotNull($distribution->last_attempt_at);
        $this->assertNull($distribution->processed_at);

        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertNotNull($attempt->completed_at);
        $this->assertSame(NotificationDistributionFinalizer::FAILURE_CODE, $attempt->result_code);
        $this->assertSame(NotificationDistributionFinalizer::FAILURE_MESSAGE, $attempt->result_message);
        $this->assertStringNotContainsString('Titre secret échec', (string) $attempt->result_message);
        $this->assertStringNotContainsString('Corps secret échec', (string) $attempt->result_message);

        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('critical');
        Log::shouldNotHaveReceived('alert');
        Log::shouldNotHaveReceived('emergency');
        Log::shouldNotHaveReceived('info', [\Mockery::type('string')]);

        $this->app->call([$job, 'handle']);

        $this->assertDatabaseCount('notification_attempts', 1);
        $this->assertSame(
            NotificationDistributionStatus::RetryPending,
            NotificationDistribution::query()->findOrFail($distributionId)->status,
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_identical_request_after_processing_returns_existing_without_new_attempt_or_delivery(): void
    {
        $recipient = $this->createRecipient('idempotence-after-processing@example.test');
        $request = $this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            idempotencyKey: 'processing-idempotence-key',
        );

        $first = $this->dispatch($request);
        $second = $this->dispatch($request);

        $this->assertSame(NotificationRequestOutcome::Accepted, $first->outcome);
        $this->assertSame(NotificationRequestOutcome::Existing, $second->outcome);
        $this->assertSame($first->requestId, $second->requestId);
        $this->assertSame(
            $first->distributions[0]->distributionId,
            $second->distributions[0]->distributionId,
        );
        $this->assertSame(
            NotificationDistributionStatus::Succeeded,
            $second->distributions[0]->status,
        );
        $this->assertSame(1, $second->distributions[0]->attempts);
        $this->assertNotNull($second->distributions[0]->processedAt);

        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 1);
        $this->assertDatabaseCount('notification_attempts', 1);
        $this->assertSame(1, $recipient->notifications()->count());
    }

    public function test_finalization_persistence_failure_is_not_masked_and_does_not_declare_success(): void
    {
        $recipient = $this->createRecipient('persistence-failure@example.test');
        Queue::fake();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: 'Titre persistance',
            body: 'Corps persistance',
        ));

        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);

        Event::listen(NotificationSent::class, static function (): void {
            Schema::drop('notification_attempts');
        });

        try {
            $this->app->call([$job, 'handle']);
            $this->fail('Un échec de persistance de la finalisation ne doit pas être masqué.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Le traitement de la notification est indisponible.', $exception->getMessage());
            $this->assertStringNotContainsString('Titre persistance', $exception->getMessage());
            $this->assertStringNotContainsString('Corps persistance', $exception->getMessage());
            $this->assertStringNotContainsString('persistence-failure@example.test', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(NotificationDistributionStatus::Processing, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->processed_at);
        $this->assertFalse(Schema::hasTable('notification_attempts'));
        $this->assertSame(1, $recipient->notifications()->count());
    }
}
