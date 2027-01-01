<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\ProcessNotificationMaintenance;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use App\Shared\Notifications\Services\NotificationMaintenanceService;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use App\Shared\Notifications\Support\NotificationReconciliationResolution;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class NotificationPersistenceSanitizationTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('f', 32)),
            'app.previous_keys' => [],
        ]);
    }

    /**
     * @return array{distributionId: string, attemptId: string}
     */
    private function uncertainDistribution(): array
    {
        Queue::fake();
        $recipient = $this->createRecipient((string) Str::uuid().'@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);
        $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim);
        $this->app->make(NotificationDistributionFinalizer::class)->markUncertain(
            $claim,
            'transport_ambiguous',
            'L’issue de l’envoi de la notification est indéterminée.',
        );

        return ['distributionId' => $distributionId, 'attemptId' => $claim->attemptId];
    }

    public function test_resolve_uncertain_wraps_database_failure_without_leaking_sql_or_operator_data(): void
    {
        $state = $this->uncertainDistribution();

        DB::unprepared(
            "CREATE TRIGGER notification_reconciliations_insert_guard
            BEFORE INSERT ON notification_reconciliations
            BEGIN
                SELECT RAISE(ABORT, 'sql-secret-reconciliation');
            END;",
        );

        try {
            $this->app->make(NotificationReconciliationService::class)->resolveUncertain(
                $state['distributionId'],
                new NotificationReconciliationResolution(
                    decision: NotificationReconciliationDecision::ConfirmedSucceeded,
                    actorType: 'user',
                    actorId: 'actor-secret-42',
                    justification: 'justification-secret-value',
                    evidenceReference: 'evidence-secret-value',
                ),
            );
            $this->fail('Une erreur SQL doit être convertie en erreur générique.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La réconciliation des notifications est indisponible.', $exception->getMessage());
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sql-secret', $exception->getMessage());
            $this->assertStringNotContainsString('SELECT', $exception->getMessage());
            $this->assertStringNotContainsString('notification_reconciliations', $exception->getMessage());
            $this->assertStringNotContainsString('justification-secret-value', $exception->getMessage());
            $this->assertStringNotContainsString('evidence-secret-value', $exception->getMessage());
            $this->assertStringNotContainsString('actor-secret-42', $exception->getMessage());
        }

        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Uncertain, $attempt->failure_category);
        $this->assertDatabaseCount('notification_reconciliations', 0);
    }

    public function test_resolve_uncertain_wraps_missing_table_failure_generically(): void
    {
        $state = $this->uncertainDistribution();
        Schema::drop('notification_reconciliations');

        try {
            $this->app->make(NotificationReconciliationService::class)->resolveUncertain(
                $state['distributionId'],
                new NotificationReconciliationResolution(
                    NotificationReconciliationDecision::ConfirmedSucceeded,
                    'user',
                    '42',
                    'justification-secret-value',
                    'evidence-secret-value',
                ),
            );
            $this->fail('Une table absente doit produire une erreur générique.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La réconciliation des notifications est indisponible.', $exception->getMessage());
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('notification_reconciliations', $exception->getMessage());
            $this->assertStringNotContainsString('justification-secret-value', $exception->getMessage());
            $this->assertStringNotContainsString('evidence-secret-value', $exception->getMessage());
        }
    }

    public function test_maintenance_entrypoints_wrap_missing_table_errors_generically(): void
    {
        Schema::drop('notification_distributions');

        $service = $this->app->make(NotificationMaintenanceService::class);

        foreach ([
            fn () => $service->expireExhaustedRetries(),
            fn () => $service->run(),
            fn () => $this->app->make(NotificationDistributionScheduler::class)->dispatchDue(),
            fn () => $this->app->call([new ProcessNotificationMaintenance, 'handle']),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Une erreur SQL de maintenance doit produire une exception générique.');
            } catch (RuntimeException $exception) {
                $this->assertSame('La maintenance des notifications est indisponible.', $exception->getMessage());
                $this->assertNotInstanceOf(QueryException::class, $exception);
                $this->assertNull($exception->getPrevious());
                $this->assertStringNotContainsString('notification_distributions', $exception->getMessage());
                $this->assertStringNotContainsString('SQLSTATE', $exception->getMessage());
            }
        }
    }

    public function test_maintenance_expire_wraps_transaction_error_and_preserves_state(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('maintenance-expire-error@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $future = now()->addHour();

        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'attempt_count' => 8,
            'next_attempt_at' => $future,
            'dispatch_reserved_until' => $future,
            'claim_token' => null,
        ]);

        DB::unprepared(
            "CREATE TRIGGER notification_distributions_expire_guard
            BEFORE UPDATE ON notification_distributions
            BEGIN
                SELECT RAISE(ABORT, 'sql-secret-maintenance-update');
            END;",
        );

        try {
            $this->app->make(NotificationMaintenanceService::class)->expireExhaustedRetries();
            $this->fail('Une erreur transactionnelle doit être convertie en exception générique.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La maintenance des notifications est indisponible.', $exception->getMessage());
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sql-secret-maintenance-update', $exception->getMessage());
            $this->assertStringNotContainsString('notification_distributions', $exception->getMessage());
        }

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertNotNull($distribution->dispatch_reserved_until);
        $this->assertNull($distribution->processed_at);
    }
}
