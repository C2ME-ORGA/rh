<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationRetryPolicy;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

class NotificationDistributionClaimTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('u', 32)),
            'app.previous_keys' => [],
        ]);
    }

    private function plannedDistributionId(): string
    {
        $recipient = $this->createRecipient((string) Str::uuid().'@example.test');

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        return $result->distributions[0]->distributionId;
    }

    public function test_claim_transitions_planned_distribution_and_creates_attempt(): void
    {
        Queue::fake();
        $distributionId = $this->plannedDistributionId();
        $claimer = $this->app->make(NotificationDistributionClaimer::class);

        $claim = $claimer->claim($distributionId);

        $this->assertNotNull($claim);
        $this->assertSame($distributionId, $claim->distributionId);
        $this->assertSame(1, $claim->attemptNumber);
        $this->assertSame(NotificationChannel::Internal, $claim->channel);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(NotificationDistributionStatus::Processing, $distribution->status);
        $this->assertSame(1, $distribution->attempt_count);
        $this->assertNotNull($distribution->last_attempt_at);
        $this->assertNull($distribution->processed_at);

        $this->assertDatabaseHas('notification_attempts', [
            'id' => $claim->attemptId,
            'distribution_id' => $distributionId,
            'attempt_number' => 1,
            'status' => NotificationAttemptStatus::Processing->value,
            'result' => null,
            'completed_at' => null,
            'result_code' => null,
            'result_message' => null,
        ]);
    }

    public function test_two_workers_cannot_claim_same_distribution_on_sqlite_sequential_execution(): void
    {
        Queue::fake();
        $distributionId = $this->plannedDistributionId();

        $retryPolicy = $this->app->make(NotificationRetryPolicy::class);
        $firstWorker = new NotificationDistributionClaimer($retryPolicy);
        $secondWorker = new NotificationDistributionClaimer($retryPolicy);

        $firstClaim = $firstWorker->claim($distributionId);
        $secondClaim = $secondWorker->claim($distributionId);

        $this->assertNotNull($firstClaim);
        $this->assertNull($secondClaim);
        $this->assertDatabaseCount('notification_attempts', 1);
        $this->assertSame(
            NotificationDistributionStatus::Processing,
            NotificationDistribution::query()->findOrFail($distributionId)->status,
        );
    }

    public function test_claim_is_noop_for_already_processing_or_terminal_distribution(): void
    {
        Queue::fake();
        $claimer = $this->app->make(NotificationDistributionClaimer::class);

        foreach ([
            NotificationDistributionStatus::Processing,
            NotificationDistributionStatus::Succeeded,
            NotificationDistributionStatus::RetryPending,
            NotificationDistributionStatus::DefinitiveFailed,
            NotificationDistributionStatus::Uncertain,
        ] as $status) {
            $distributionId = $this->plannedDistributionId();
            DB::table('notification_distributions')->where('id', $distributionId)->update([
                'status' => $status->value,
            ]);

            $this->assertNull($claimer->claim($distributionId));
            $this->assertDatabaseMissing('notification_attempts', [
                'distribution_id' => $distributionId,
            ]);
        }
    }

    public function test_claim_persistence_error_is_not_masked_and_rolls_back_distribution_transition(): void
    {
        Queue::fake();
        $distributionId = $this->plannedDistributionId();
        $now = now();

        DB::table('notification_attempts')->insert([
            'id' => (string) Str::uuid(),
            'distribution_id' => $distributionId,
            'attempt_number' => 1,
            'status' => NotificationAttemptStatus::Processing->value,
            'result' => null,
            'started_at' => $now,
            'completed_at' => null,
            'result_code' => null,
            'result_message' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
            $this->fail('Une erreur de persistance de la tentative ne doit pas être masquée.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Le traitement de la notification est indisponible.', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(NotificationDistributionStatus::Planned, $distribution->status);
        $this->assertSame(0, $distribution->attempt_count);
        $this->assertNull($distribution->last_attempt_at);
        $this->assertDatabaseCount('notification_attempts', 1);
    }
}
