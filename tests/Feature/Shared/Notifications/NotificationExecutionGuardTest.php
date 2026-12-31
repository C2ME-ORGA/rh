<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

class NotificationExecutionGuardTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('y', 32)),
            'app.previous_keys' => [],
        ]);
    }

    /**
     * @return array{distributionId: string, claim: NotificationDistributionClaim}
     */
    private function claimedDistribution(): array
    {
        Queue::fake();
        $recipient = $this->createRecipient((string) Str::uuid().'@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);

        $this->assertInstanceOf(NotificationDistributionClaim::class, $claim);

        return ['distributionId' => $distributionId, 'claim' => $claim];
    }

    public function test_replaced_claim_token_prevents_execution_start_and_finalization(): void
    {
        ['distributionId' => $distributionId, 'claim' => $claim] = $this->claimedDistribution();

        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'claim_token' => (string) Str::uuid(),
        ]);

        $guard = $this->app->make(NotificationDistributionExecutionGuard::class);
        $this->assertFalse($guard->markExecutionStarted($claim));

        $attempt = NotificationAttempt::query()->whereKey($claim->attemptId)->firstOrFail();
        $this->assertSame(NotificationAttemptStatus::Processing, $attempt->status);
        $this->assertNull($attempt->execution_started_at);

        $finalizer = $this->app->make(NotificationDistributionFinalizer::class);

        try {
            $finalizer->markSucceeded($claim, 'reference');
            $this->fail('Le token remplacé doit empêcher la finalisation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Le traitement de la notification est indisponible.', $exception->getMessage());
        }

        $this->assertSame(
            NotificationDistributionStatus::Processing,
            NotificationDistribution::query()->findOrFail($distributionId)->status,
        );
        $this->assertSame(
            NotificationAttemptStatus::Processing,
            NotificationAttempt::query()->whereKey($claim->attemptId)->firstOrFail()->status,
        );
    }

    public function test_old_worker_cannot_start_execution_after_reconciliation(): void
    {
        ['distributionId' => $distributionId, 'claim' => $claim] = $this->claimedDistribution();

        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => now()->subHours(2),
        ]);

        $reconciled = $this->app->make(NotificationReconciliationService::class)->reconcileStaleProcessing();
        $this->assertSame(1, $reconciled);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->whereKey($claim->attemptId)->firstOrFail();
        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertNull($distribution->claim_token);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Failed, $attempt->result);
        $this->assertNull($attempt->execution_started_at);

        $guard = $this->app->make(NotificationDistributionExecutionGuard::class);
        $this->assertFalse($guard->markExecutionStarted($claim));
        $this->assertNull(
            NotificationAttempt::query()->whereKey($claim->attemptId)->firstOrFail()->execution_started_at,
        );
    }

    public function test_finalizer_requires_execution_marker_without_partial_update(): void
    {
        ['distributionId' => $distributionId, 'claim' => $claim] = $this->claimedDistribution();
        $originalToken = NotificationDistribution::query()->findOrFail($distributionId)->claim_token;

        $finalizer = $this->app->make(NotificationDistributionFinalizer::class);

        try {
            $finalizer->markSucceeded($claim, 'reference');
            $this->fail('Le marqueur d’exécution est requis pour confirmer un succès.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Le traitement de la notification est indisponible.', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->whereKey($claim->attemptId)->firstOrFail();
        $this->assertSame(NotificationDistributionStatus::Processing, $distribution->status);
        $this->assertSame($originalToken, $distribution->claim_token);
        $this->assertSame(NotificationAttemptStatus::Processing, $attempt->status);
        $this->assertNull($attempt->result);
    }

    public function test_stale_worker_cannot_finalize_after_reconciliation_changed_distribution(): void
    {
        ['distributionId' => $distributionId, 'claim' => $claim] = $this->claimedDistribution();
        $guard = $this->app->make(NotificationDistributionExecutionGuard::class);
        $this->assertTrue($guard->markExecutionStarted($claim));

        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'status' => NotificationDistributionStatus::Uncertain->value,
            'claim_token' => null,
        ]);

        $finalizer = $this->app->make(NotificationDistributionFinalizer::class);

        try {
            $finalizer->markUncertain($claim, 'late', 'late-result');
            $this->fail('Un ancien worker ne doit pas pouvoir écrire après réconciliation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Le traitement de la notification est indisponible.', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->whereKey($claim->attemptId)->firstOrFail();
        $this->assertSame(NotificationDistributionStatus::Uncertain, $distribution->status);
        $this->assertSame(NotificationAttemptStatus::Processing, $attempt->status);
        $this->assertNull($attempt->result);
    }
}
