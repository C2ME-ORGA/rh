<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionProcessor;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class NotificationPlannedRecoveryTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'app.previous_keys' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_dispatch_reservation_prevents_reemission_until_expiration_then_recovers(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:00');
        Queue::fake();
        $recipient = $this->createRecipient('planned-recovery@example.test');

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $distribution = NotificationDistribution::query()->findOrFail($distributionId);

        $this->assertSame(NotificationDistributionStatus::Planned, $distribution->status);
        $this->assertSame(1, $distribution->dispatch_count);
        $this->assertNotNull($distribution->last_dispatched_at);
        $this->assertNotNull($distribution->dispatch_reserved_until);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        $scheduler = $this->app->make(NotificationDistributionScheduler::class);
        $this->assertSame(0, $scheduler->dispatchDue());
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        Carbon::setTestNow(Carbon::now()->addSeconds(901));

        $this->assertSame(1, $scheduler->dispatchDue());
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
        $this->assertSame(
            2,
            NotificationDistribution::query()->findOrFail($distributionId)->dispatch_count,
        );
    }

    public function test_expired_planned_distribution_without_job_is_recovered_and_duplicate_jobs_are_neutralized(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('planned-lost-job@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $distributionId = $result->distributions[0]->distributionId;

        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'last_dispatched_at' => null,
            'dispatch_count' => 0,
            'dispatch_reserved_until' => null,
        ]);

        $scheduler = $this->app->make(NotificationDistributionScheduler::class);
        $this->assertSame(1, $scheduler->dispatchDue());
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);

        $processor = $this->app->make(NotificationDistributionProcessor::class);
        $processor->process($distributionId);
        $processor->process($distributionId);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNull($distribution->claim_token);
        $this->assertNull($distribution->dispatch_reserved_until);
        $this->assertDatabaseCount('notification_attempts', 1);
        $this->assertSame(1, $recipient->notifications()->count());
    }

    public function test_dispatch_failure_never_marks_distribution_processed_and_releases_reservation(): void
    {
        Queue::fake();
        Queue::beforePushing(static function (): void {
            throw new RuntimeException('queue-secret');
        });
        $recipient = $this->createRecipient('planned-dispatch-failure@example.test');

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));
            $this->fail('Une erreur de dispatch doit être remontée.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La distribution de la notification a échoué.', $exception->getMessage());
            $this->assertStringNotContainsString('queue-secret', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->firstOrFail();
        $this->assertSame(NotificationDistributionStatus::Planned, $distribution->status);
        $this->assertSame(1, $distribution->dispatch_count);
        $this->assertNotNull($distribution->last_dispatched_at);
        $this->assertNull($distribution->dispatch_reserved_until);
        $this->assertDatabaseCount('notification_attempts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }
}
