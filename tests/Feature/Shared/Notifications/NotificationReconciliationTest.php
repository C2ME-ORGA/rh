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
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use App\Shared\Notifications\Support\NotificationReconciliationException;
use App\Shared\Notifications\Support\NotificationReconciliationResolution;
use DateTimeImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

class NotificationReconciliationTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('c', 32)),
            'app.previous_keys' => [],
        ]);
    }

    /**
     * @return array{
     *     distributionId: string,
     *     attemptId: string,
     *     recipient: User
     * }
     */
    private function uncertainEmailDistribution(): array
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
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );
        $this->app->make(NotificationDistributionFinalizer::class)->markUncertain(
            $claim,
            'transport_ambiguous',
            'L’issue de l’envoi de la notification est indéterminée.',
        );

        return [
            'distributionId' => $distributionId,
            'attemptId' => $claim->attemptId,
            'recipient' => $recipient,
        ];
    }

    public function test_resolution_requires_actor_justification_and_evidence(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        foreach ([
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                '',
                '42',
                'justification',
                'evidence',
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'user',
                '',
                'justification',
                'evidence',
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'user',
                '42',
                ' ',
                'evidence',
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'user',
                '42',
                'justification',
                null,
            ),
        ] as $resolution) {
            try {
                $service->resolveUncertain($state['distributionId'], $resolution);
                $this->fail('Une résolution incomplète doit être refusée.');
            } catch (NotificationReconciliationException) {
                $this->assertSame(
                    NotificationDistributionStatus::Uncertain,
                    NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
                );
            }
        }
    }

    public function test_confirmed_success_preserves_attempt_history_and_records_actor_and_evidence(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
            decision: NotificationReconciliationDecision::ConfirmedSucceeded,
            actorType: 'user',
            actorId: '42',
            justification: 'Accusé fournisseur vérifié.',
            evidenceReference: 'provider:ticket-123',
        ));

        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
        $this->assertNotNull($distribution->processed_at);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Uncertain, $attempt->failure_category);
        $this->assertSame('transport_ambiguous', $attempt->result_code);
        $this->assertSame(NotificationReconciliationDecision::ConfirmedSucceeded, $reconciliation->decision);
        $this->assertSame('uncertain', $reconciliation->before_status);
        $this->assertSame('succeeded', $reconciliation->after_status);
        $this->assertSame('user', $reconciliation->actor_type);
        $this->assertSame('42', $reconciliation->actor_id);
        $this->assertSame('Accusé fournisseur vérifié.', $reconciliation->justification);
        $this->assertSame('provider:ticket-123', $reconciliation->evidence_reference);
        $this->assertNotNull($reconciliation->resolved_at);

        try {
            $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
                NotificationReconciliationDecision::KeepUncertain,
                'user',
                '42',
                'Nouvelle tentative concurrente.',
                null,
            ));
            $this->fail('Une distribution résolue ne doit pas être réconciliée une seconde fois.');
        } catch (RuntimeException) {
            $this->assertSame(
                NotificationDistributionStatus::Succeeded,
                NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
            );
        }
    }

    public function test_confirmed_not_sent_retry_requires_quiescence_then_schedules_retry(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        try {
            $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
                decision: NotificationReconciliationDecision::ConfirmedNotSentRetry,
                actorType: 'user',
                actorId: '42',
                justification: 'Preuve de non-envoi.',
                evidenceReference: 'provider:ticket-456',
            ));
            $this->fail('La preuve de quiescence doit être obligatoire.');
        } catch (NotificationReconciliationException) {
            $this->assertSame(
                NotificationDistributionStatus::Uncertain,
                NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
            );
            Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
        }

        $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
            decision: NotificationReconciliationDecision::ConfirmedNotSentRetry,
            actorType: 'user',
            actorId: '42',
            justification: 'Processus arrêté et non-envoi confirmé.',
            evidenceReference: 'provider:ticket-456',
            workerQuiescenceReference: 'supervisor:stop:789',
            workerQuiescenceConfirmedAt: new DateTimeImmutable('2026-04-01 12:30:00'),
        ));

        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertNull($distribution->processed_at);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationReconciliationDecision::ConfirmedNotSentRetry, $reconciliation->decision);
        $this->assertSame('retry_pending', $reconciliation->after_status);
        $this->assertSame('supervisor:stop:789', $reconciliation->worker_quiescence_reference);
        $this->assertNotNull($reconciliation->worker_quiescence_confirmed_at);
        $this->assertNotNull($reconciliation->resolved_at);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_confirmed_not_sent_terminal_requires_evidence_and_quiescence(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        try {
            $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
                decision: NotificationReconciliationDecision::ConfirmedNotSentTerminal,
                actorType: 'user',
                actorId: '42',
                justification: 'Non-envoi sans preuve de quiescence.',
                evidenceReference: 'provider:ticket-777',
            ));
            $this->fail('La preuve de quiescence doit être obligatoire pour un non-envoi terminal.');
        } catch (NotificationReconciliationException) {
            $this->assertSame(
                NotificationDistributionStatus::Uncertain,
                NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
            );
        }

        $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
            decision: NotificationReconciliationDecision::ConfirmedNotSentTerminal,
            actorType: 'user',
            actorId: '42',
            justification: 'Non-envoi confirmé et reprise abandonnée.',
            evidenceReference: 'provider:ticket-777',
            workerQuiescenceReference: 'supervisor:stop:999',
            workerQuiescenceConfirmedAt: new DateTimeImmutable('2026-04-01 12:35:00'),
        ));

        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
        $this->assertNotNull($distribution->processed_at);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationReconciliationDecision::ConfirmedNotSentTerminal, $reconciliation->decision);
        $this->assertSame('definitive_failed', $reconciliation->after_status);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_keep_uncertain_records_decision_without_retry(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
            decision: NotificationReconciliationDecision::KeepUncertain,
            actorType: 'user',
            actorId: '42',
            justification: 'Aucune preuve suffisante.',
            evidenceReference: null,
        ));

        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
        $reconciliation = NotificationReconciliation::query()->firstOrFail();
        $this->assertSame(NotificationReconciliationDecision::KeepUncertain, $reconciliation->decision);
        $this->assertSame('uncertain', $reconciliation->after_status);
        $this->assertNotNull($reconciliation->resolved_at);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_resolution_fields_are_validated_before_transaction(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        $invalidResolutions = [
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                str_repeat('a', 33),
                '42',
                'Justification valide.',
                'evidence',
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'user',
                str_repeat('1', 65),
                'Justification valide.',
                'evidence',
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'user',
                '42',
                str_repeat('j', 2001),
                'evidence',
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'user',
                '42',
                'Justification valide.',
                str_repeat('e', 256),
            ),
            new NotificationReconciliationResolution(
                NotificationReconciliationDecision::ConfirmedNotSentRetry,
                'user',
                '42',
                'Justification valide.',
                'evidence',
                str_repeat('q', 256),
                new DateTimeImmutable('2026-04-01 12:30:00'),
            ),
        ];

        foreach ($invalidResolutions as $resolution) {
            try {
                $service->resolveUncertain($state['distributionId'], $resolution);
                $this->fail('Une résolution hors limites doit être refusée.');
            } catch (NotificationReconciliationException $exception) {
                $this->assertSame('La résolution de réconciliation est invalide.', $exception->getMessage());
            }
        }

        $this->assertDatabaseCount('notification_reconciliations', 0);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
    }

    public function test_resolution_accepts_documented_maximum_lengths(): void
    {
        $state = $this->uncertainEmailDistribution();
        $service = $this->app->make(NotificationReconciliationService::class);

        $service->resolveUncertain($state['distributionId'], new NotificationReconciliationResolution(
            decision: NotificationReconciliationDecision::ConfirmedSucceeded,
            actorType: str_repeat('t', 32),
            actorId: str_repeat('i', 64),
            justification: str_repeat('j', 2000),
            evidenceReference: str_repeat('e', 255),
        ));

        $reconciliation = NotificationReconciliation::query()->firstOrFail();
        $this->assertSame(32, mb_strlen((string) $reconciliation->actor_type));
        $this->assertSame(64, mb_strlen((string) $reconciliation->actor_id));
        $this->assertSame(2000, mb_strlen((string) $reconciliation->justification));
        $this->assertSame(255, mb_strlen((string) $reconciliation->evidence_reference));
    }
}
