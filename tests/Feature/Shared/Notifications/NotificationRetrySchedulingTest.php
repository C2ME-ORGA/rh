<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionProcessor;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use Carbon\Carbon;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Queue;
use ReflectionClass;
use Tests\Feature\Shared\Notifications\NotificationDeliveryTestCase;
use Throwable;
use UnexpectedValueException;

class NotificationRetrySchedulingTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'app.previous_keys' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function fakeMailChannel(Throwable $exception): void
    {
        $manager = $this->app->make(ChannelManager::class);
        $manager->extend('mail', static function () use ($exception): object {
            return new class($exception) {
                public function __construct(private readonly Throwable $exception) {}

                public function send(mixed $notifiable, Notification $notification): void
                {
                    throw $this->exception;
                }
            };
        });
    }

    public function test_resilience_configuration_and_job_timeouts_are_aligned(): void
    {
        $this->assertSame(8, config('notifications.retry.max_attempts'));
        $this->assertSame(60, config('notifications.retry.base_delay_seconds'));
        $this->assertSame(2, config('notifications.retry.multiplier'));
        $this->assertSame(3600, config('notifications.retry.max_delay_seconds'));
        $this->assertSame(0.25, config('notifications.retry.jitter_ratio'));
        $this->assertSame(86400, config('notifications.retry.max_age_seconds'));
        $this->assertSame(600, config('notifications.reconciliation.stale_after_seconds'));
        $this->assertSame(30, config('mail.mailers.smtp.timeout'));

        $reflection = new ReflectionClass(SendNotificationDistribution::class);
        $this->assertSame(1, $reflection->getAttributes(Tries::class)[0]->newInstance()->tries);
        $this->assertSame(1, $reflection->getAttributes(MaxExceptions::class)[0]->newInstance()->maxExceptions);
        $this->assertSame(60, $reflection->getAttributes(Timeout::class)[0]->newInstance()->timeout);

        $retryAfter = (int) config('queue.connections.database.retry_after');
        $this->assertGreaterThanOrEqual(90, $retryAfter);
        $this->assertGreaterThan(60, $retryAfter);
    }

    public function test_eight_temporary_failures_exhaust_budget_and_preserve_attempt_history(): void
    {
        Carbon::setTestNow('2026-02-01 10:00:00');
        Queue::fake();
        $this->fakeMailChannel(new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('temporary', 421));

        $recipient = $this->createRecipient('retry-budget@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            idempotencyKey: 'retry-budget-key-0001',
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $processor = $this->app->make(NotificationDistributionProcessor::class);

        for ($attemptNumber = 1; $attemptNumber <= 8; $attemptNumber++) {
            if ($attemptNumber > 1) {
                $distribution = NotificationDistribution::query()->findOrFail($distributionId);
                $nextAttemptAt = $distribution->next_attempt_at;

                if ($nextAttemptAt === null) {
                    throw new UnexpectedValueException('Date de reprise absente.');
                }

                Carbon::setTestNow($nextAttemptAt->copy()->addSecond());
            }

            $processor->process($distributionId);

            $distribution = NotificationDistribution::query()->findOrFail($distributionId);
            $attempt = NotificationAttempt::query()
                ->where('distribution_id', $distributionId)
                ->where('attempt_number', $attemptNumber)
                ->firstOrFail();

            $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
            $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
            $this->assertSame(NotificationFailureCategory::Temporary, $attempt->failure_category);
            $this->assertSame('smtp_temporary_421', $attempt->result_code);
            $this->assertSame($attemptNumber, $distribution->attempt_count);

            if ($attemptNumber < 8) {
                $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
                $this->assertNotNull($distribution->next_attempt_at);
                $this->assertGreaterThan(now()->getTimestamp(), $distribution->next_attempt_at->getTimestamp());
                $this->assertNull($distribution->processed_at);
            } else {
                $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
                $this->assertNull($distribution->next_attempt_at);
                $this->assertNotNull($distribution->processed_at);
            }
        }

        $this->assertDatabaseCount('notification_attempts', 8);
        $this->assertSame(
            [1, 2, 3, 4, 5, 6, 7, 8],
            NotificationAttempt::query()
                ->where('distribution_id', $distributionId)
                ->orderBy('attempt_number')
                ->pluck('attempt_number')
                ->all(),
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 8);
    }
}
