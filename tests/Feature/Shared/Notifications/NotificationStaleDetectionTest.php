<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationReconciliation;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

class NotificationStaleDetectionTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'app.previous_keys' => [],
        ]);
        Carbon::setTestNow('2026-04-01 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array{
     *     distributionId: string,
     *     attemptId: string,
     *     recipient: User
     * }
     */
    private function processingDistribution(
        NotificationChannel $channel,
        Carbon $startedAt,
        ?Carbon $executionStartedAt,
    ): array {
        Queue::fake();
        $recipient = $this->createRecipient((string) Str::uuid().'@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [$channel],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => $startedAt,
            'execution_started_at' => $executionStartedAt,
            'updated_at' => $startedAt,
        ]);
        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'last_attempt_at' => $startedAt,
            'updated_at' => Carbon::now(),
        ]);

        return [
            'distributionId' => $distributionId,
            'attemptId' => $claim->attemptId,
            'recipient' => $recipient,
        ];
    }

    public function test_old_started_at_with_recent_execution_is_not_blocked(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Email,
            Carbon::parse('2026-04-01 11:00:00'),
            Carbon::parse('2026-04-01 11:55:00'),
        );

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(0, $count);
        $this->assertSame(
            NotificationDistributionStatus::Processing,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
        $this->assertSame(
            NotificationAttemptStatus::Processing,
            NotificationAttempt::query()->findOrFail($state['attemptId'])->status,
        );
        $this->assertDatabaseCount('notification_reconciliations', 0);
    }

    public function test_old_started_at_without_execution_marker_is_blocked_and_retried(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Email,
            Carbon::parse('2026-04-01 11:00:00'),
            null,
        );

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(1, $count);
        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertNull($distribution->claim_token);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Internal, $attempt->failure_category);
        $this->assertSame('worker_interrupted_before_execution', $attempt->result_code);
        $this->assertSame(NotificationReconciliationDecision::ConfirmedNotSentRetry, $reconciliation->decision);
        $this->assertSame('worker_interrupted_before_execution', $reconciliation->detected_reason);
        $this->assertSame('system', $reconciliation->actor_type);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_recent_started_at_without_execution_marker_is_not_blocked(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Email,
            Carbon::parse('2026-04-01 11:55:00'),
            null,
        );

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(0, $count);
        $this->assertSame(
            NotificationDistributionStatus::Processing,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
    }

    public function test_old_execution_marker_on_email_becomes_uncertain_without_retry(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Email,
            Carbon::parse('2026-04-01 11:00:00'),
            Carbon::parse('2026-04-01 11:01:00'),
        );

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(1, $count);
        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::Uncertain, $distribution->status);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Uncertain, $attempt->failure_category);
        $this->assertSame('worker_interrupted_after_execution_started', $attempt->result_code);
        $this->assertSame(NotificationReconciliationDecision::Unresolved, $reconciliation->decision);
        $this->assertNull($reconciliation->resolved_at);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_execution_marker_exactly_at_cutoff_is_blocked(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Email,
            Carbon::parse('2026-04-01 11:00:00'),
            Carbon::parse('2026-04-01 11:50:00'),
        );

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(1, $count);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
    }

    public function test_old_execution_marker_on_internal_without_row_confirms_non_delivery_and_retries(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Internal,
            Carbon::parse('2026-04-01 11:00:00'),
            Carbon::parse('2026-04-01 11:01:00'),
        );

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(1, $count);
        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Internal, $attempt->failure_category);
        $this->assertSame('internal_delivery_not_persisted', $attempt->result_code);
        $this->assertSame(NotificationReconciliationDecision::ConfirmedNotSentRetry, $reconciliation->decision);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_old_execution_marker_on_internal_with_existing_row_confirms_success(): void
    {
        $state = $this->processingDistribution(
            NotificationChannel::Internal,
            Carbon::parse('2026-04-01 11:00:00'),
            Carbon::parse('2026-04-01 11:01:00'),
        );
        $now = Carbon::now();

        DB::table('notifications')->insert([
            'id' => $state['attemptId'],
            'type' => 'employees.contract_expiring',
            'notifiable_type' => User::class,
            'notifiable_id' => $state['recipient']->id,
            'data' => '{}',
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $count = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();

        $this->assertSame(1, $count);
        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
        $this->assertNotNull($distribution->processed_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Succeeded, $attempt->result);
        $this->assertSame($state['attemptId'], $attempt->provider_reference);
        $this->assertSame(NotificationReconciliationDecision::ConfirmedSucceeded, $reconciliation->decision);
        $this->assertSame('worker_interrupted_after_execution', $reconciliation->detected_reason);
    }
}
