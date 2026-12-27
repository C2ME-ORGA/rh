<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Exceptions\AuditConfigurationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AuditIncidentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();

        config()->set([
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => ['ops@example.test'],
        ]);
    }

    public function test_audit_write_failure_reports_a_critical_incident_and_preserves_the_exception(): void
    {
        Mail::fake();

        $eventUuid = (string) Str::uuid();
        $correlationId = (string) Str::uuid();
        $logger = $this->app->make(AuditLogger::class);

        $logger->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            correlationId: $correlationId,
            eventUuid: $eventUuid,
        ));

        $caught = null;

        try {
            $logger->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                correlationId: $correlationId,
                eventUuid: $eventUuid,
            ));
        } catch (QueryException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertDatabaseCount('activity_log', 1);
        Mail::assertSentCount(1);

        $mail = Mail::sent(AuditIncidentNotification::class)->first();
        $this->assertInstanceOf(AuditIncidentNotification::class, $mail);
        $this->assertSame(AuditIncidentCode::AuditWriteFailed, $mail->incident->code);
        $this->assertSame('user.created', $mail->incident->action);
        $this->assertSame($correlationId, $mail->incident->correlationId);
        $this->assertStringContainsString('UniqueConstraintViolationException', $mail->incident->summary);
    }

    public function test_failure_event_recording_failure_reports_the_dedicated_critical_incident(): void
    {
        Mail::fake();

        $eventUuid = (string) Str::uuid();
        $logger = $this->app->make(AuditLogger::class);

        $logger->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        $caught = null;

        try {
            $logger->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                outcome: AuditOutcome::Failure,
                failureReason: AuditFailureReason::OperationFailed,
                eventUuid: $eventUuid,
            ));
        } catch (QueryException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertDatabaseCount('activity_log', 1);

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditFailureEventRecordingFailed
                && $mail->incident->action === 'user.created',
        );
    }

    public function test_audit_configuration_inconsistency_reports_a_critical_corruption_incident(): void
    {
        Mail::fake();

        $previousModel = config('activitylog.activity_model');
        config()->set('activitylog.activity_model', \stdClass::class);

        $caught = null;

        try {
            $this->app->make(AuditLogger::class)->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
            ));
        } catch (AuditConfigurationException $exception) {
            $caught = $exception;
        } finally {
            config()->set('activitylog.activity_model', $previousModel);
        }

        $this->assertInstanceOf(AuditConfigurationException::class, $caught);

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditCorruptionDetected,
        );
    }

    public function test_business_exception_is_preserved_when_failure_audit_and_alert_channels_fail(): void
    {
        config()->set('audit.alerts.mailer', 'log');

        Log::spy();
        Mail::fake();

        $duplicateUuid = (string) Str::uuid();

        $this->app->make(AuditLogger::class)->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $duplicateUuid,
        ));

        $caught = null;

        try {
            $this->app->make(AuditTransactionManager::class)->run(
                operation: function (): never {
                    throw new RuntimeException('Business failure must remain visible');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    outcome: AuditOutcome::Failure,
                    failureReason: AuditFailureReason::OperationFailed,
                    eventUuid: $duplicateUuid,
                ),
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Business failure must remain visible', $caught->getMessage());
        $this->assertDatabaseCount('activity_log', 1);

        Mail::assertNothingSent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'audit_alert_mail_delivery_failed')
            ->atLeast()->once();
    }
}
