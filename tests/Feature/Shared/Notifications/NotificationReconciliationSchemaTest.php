<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationReconciliation;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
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
use LogicException;

class NotificationReconciliationSchemaTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('d', 32)),
            'app.previous_keys' => [],
        ]);
    }

    public function test_reconciliation_table_exposes_expected_columns_and_relations(): void
    {
        $this->assertTrue(Schema::hasColumns('notification_reconciliations', [
            'id',
            'distribution_id',
            'attempt_id',
            'detected_at',
            'detected_reason',
            'before_status',
            'after_status',
            'decision',
            'justification',
            'evidence_reference',
            'actor_type',
            'actor_id',
            'worker_quiescence_confirmed_at',
            'worker_quiescence_reference',
            'resolved_at',
            'created_at',
            'updated_at',
        ]));

        Queue::fake();
        $recipient = $this->createRecipient('schema-reconciliation@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        $this->app->make(NotificationDistributionExecutionGuard::class)
            ->markExecutionStarted($claim);
        $this->app->make(NotificationDistributionFinalizer::class)
            ->markUncertain($claim, 'transport_ambiguous', 'Issue indéterminée.');
        $this->app->make(NotificationReconciliationService::class)->resolveUncertain(
            $distributionId,
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::KeepUncertain,
                'user',
                '42',
                'Aucune preuve.',
                null,
            ),
        );

        $reconciliation = NotificationReconciliation::query()->firstOrFail();
        $this->assertSame(NotificationReconciliationDecision::KeepUncertain, $reconciliation->decision);
        $this->assertSame($distributionId, $reconciliation->distribution->id);
        $this->assertSame($claim->attemptId, $reconciliation->attempt->id);
    }

    public function test_attempt_result_uncertain_is_allowed_with_consistent_category_and_rejected_otherwise(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('schema-uncertain@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($result->distributions[0]->distributionId);
        $this->assertNotNull($claim);
        $now = now();

        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'status' => NotificationAttemptStatus::Completed->value,
            'result' => NotificationAttemptResult::Uncertain->value,
            'failure_category' => NotificationFailureCategory::Uncertain->value,
            'result_code' => 'ambiguous',
            'result_message' => 'Issue indéterminée.',
            'completed_at' => $now,
        ]);

        $this->assertSame(
            NotificationAttemptResult::Uncertain,
            NotificationAttempt::query()->findOrFail($claim->attemptId)->result,
        );

        foreach ([
            [
                'status' => NotificationAttemptStatus::Completed->value,
                'result' => NotificationAttemptResult::Uncertain->value,
                'failure_category' => NotificationFailureCategory::Internal->value,
            ],
            [
                'status' => NotificationAttemptStatus::Completed->value,
                'result' => NotificationAttemptResult::Failed->value,
                'failure_category' => null,
            ],
            [
                'status' => NotificationAttemptStatus::Completed->value,
                'result' => null,
                'failure_category' => NotificationFailureCategory::Internal->value,
            ],
        ] as $invalid) {
            try {
                DB::table('notification_attempts')->where('id', $claim->attemptId)->update($invalid);
                $this->fail('Un couple statut/résultat/catégorie incohérent doit être refusé.');
            } catch (QueryException) {
                $this->assertSame(
                    NotificationAttemptResult::Uncertain,
                    NotificationAttempt::query()->findOrFail($claim->attemptId)->result,
                );
            }
        }
    }

    public function test_reconciliation_migrations_rollback_and_reapply_on_clean_schema(): void
    {
        $reconciliationMigration = require database_path('migrations/2026_12_19_000007_create_notification_reconciliations_table.php');
        $resilienceMigration = require database_path('migrations/2026_12_19_000006_add_resilience_fields_to_notification_processing.php');

        try {
            $reconciliationMigration->down();
            $this->assertFalse(Schema::hasTable('notification_reconciliations'));

            $resilienceMigration->down();
            $this->assertFalse(Schema::hasColumn('notification_attempts', 'claim_token'));
            $this->assertFalse(Schema::hasColumn('notification_distributions', 'claim_token'));
        } finally {
            $resilienceMigration->up();
            $reconciliationMigration->up();
        }

        $this->assertTrue(Schema::hasTable('notification_reconciliations'));
        $this->assertTrue(Schema::hasColumn('notification_attempts', 'claim_token'));
        $this->assertTrue(Schema::hasColumn('notification_distributions', 'claim_token'));
    }

    public function test_resilience_fields_rollback_fails_closed_when_dispatch_data_exists(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('rollback-resilience@example.test');
        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $migration = require database_path('migrations/2026_12_19_000006_add_resilience_fields_to_notification_processing.php');

        try {
            $migration->down();
            $this->fail('Le rollback doit être refusé lorsqu’une réservation de dispatch existe.');
        } catch (LogicException) {
            $this->assertTrue(Schema::hasColumn('notification_distributions', 'dispatch_reserved_until'));
            $this->assertTrue(Schema::hasColumn('notification_attempts', 'failure_category'));
        }
    }

    public function test_reconciliation_rollback_fails_closed_when_decisions_exist(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('rollback-reconciliation@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        $this->app->make(NotificationDistributionExecutionGuard::class)
            ->markExecutionStarted($claim);
        $this->app->make(NotificationDistributionFinalizer::class)
            ->markUncertain($claim, 'transport_ambiguous', 'Issue indéterminée.');
        $this->app->make(NotificationReconciliationService::class)->resolveUncertain(
            $distributionId,
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::KeepUncertain,
                'user',
                '42',
                'Aucune preuve.',
                null,
            ),
        );

        $migration = require database_path('migrations/2026_12_19_000007_create_notification_reconciliations_table.php');

        try {
            $migration->down();
            $this->fail('Le rollback ne doit pas supprimer des décisions de réconciliation.');
        } catch (LogicException) {
            $this->assertTrue(Schema::hasTable('notification_reconciliations'));
        }

        $this->assertDatabaseHas('notification_reconciliations', [
            'distribution_id' => $distributionId,
            'attempt_id' => $claim->attemptId,
            'decision' => NotificationReconciliationDecision::KeepUncertain->value,
        ]);
    }
}
