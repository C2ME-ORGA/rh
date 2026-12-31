<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\ProcessNotificationMaintenance;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationReconciliation;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationMaintenanceService;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class NotificationMaintenanceTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('e', 32)),
            'app.previous_keys' => [],
        ]);
        Carbon::setTestNow('2026-05-01 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_maintenance_job_recovers_expired_planned_distribution_without_job(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('maintenance-planned@example.test');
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

        $job = new ProcessNotificationMaintenance;
        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(NotificationDistributionStatus::Planned, $distribution->status);
        $this->assertSame(1, $distribution->dispatch_count);
        $this->assertNotNull($distribution->last_dispatched_at);
        $this->assertNotNull($distribution->dispatch_reserved_until);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_maintenance_job_reconciles_stale_email_distribution_to_uncertain(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('maintenance-stale@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        $stale = Carbon::parse('2026-05-01 11:50:00');
        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => $stale,
            'execution_started_at' => $stale,
        ]);
        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'last_attempt_at' => $stale,
        ]);

        $job = new ProcessNotificationMaintenance;
        $this->app->call([$job, 'handle']);

        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($distributionId)->status,
        );
        $reconciliation = NotificationReconciliation::query()->firstOrFail();
        $this->assertSame(NotificationReconciliationDecision::Unresolved, $reconciliation->decision);
        $this->assertSame('worker_interrupted_after_execution', $reconciliation->detected_reason);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_maintenance_expires_retries_after_max_attempts_or_max_age(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('maintenance-expiry@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));
        $exhaustedId = $result->distributions[0]->distributionId;
        $expiredId = $result->distributions[1]->distributionId;
        $future = Carbon::now()->addHour();

        DB::table('notification_distributions')->where('id', $exhaustedId)->update([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'attempt_count' => 8,
            'next_attempt_at' => $future,
            'dispatch_reserved_until' => $future,
            'claim_token' => null,
        ]);
        DB::table('notification_distributions')->where('id', $expiredId)->update([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'attempt_count' => 1,
            'next_attempt_at' => $future,
            'dispatch_reserved_until' => $future,
            'claim_token' => null,
            'created_at' => Carbon::now()->subDay()->subHour(),
        ]);

        $counts = $this->app->make(NotificationMaintenanceService::class)->run();

        $this->assertSame(2, $counts['expired']);
        foreach ([$exhaustedId, $expiredId] as $distributionId) {
            $distribution = NotificationDistribution::query()->findOrFail($distributionId);
            $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
            $this->assertNull($distribution->next_attempt_at);
            $this->assertNull($distribution->dispatch_reserved_until);
            $this->assertNotNull($distribution->processed_at);
            $this->assertNull($distribution->claim_token);
        }
    }
}
