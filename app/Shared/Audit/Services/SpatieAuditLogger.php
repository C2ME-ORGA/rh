<?php

namespace App\Shared\Audit\Services;

use App\Models\User;
use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Exceptions\AuditConfigurationException;
use App\Shared\Audit\Exceptions\AuditTransactionException;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Support\AuditConfigurationGuard;
use App\Shared\Audit\Support\AuditConnectionGuard;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Audit\Support\AuditEventValidator;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SpatieAuditLogger implements AuditLogger
{
    public const string LOG_NAME = 'audit';

    private readonly AuditConfigurationGuard $configuration;

    private readonly AuditConnectionGuard $connections;

    public function __construct(
        private readonly AuditContext $context,
        ?AuditConfigurationGuard $configuration = null,
        ?AuditConnectionGuard $connections = null,
    ) {
        $this->configuration = $configuration ?? app(AuditConfigurationGuard::class);
        $this->connections = $connections ?? app(AuditConnectionGuard::class);
    }

    public function record(AuditEventData $event): void
    {
        try {
            $this->recordEvent($event);
        } catch (Throwable $exception) {
            $this->reportWriteIncident($event, $exception);

            throw $exception;
        }
    }

    private function recordEvent(AuditEventData $event): void
    {
        AuditEventValidator::assertValid($event);
        $this->configuration->assertSafe();
        $this->connections->assertNoConflictingActiveTransactions();

        $correlationId = $event->correlationId ?? $this->context->resolve();
        AuditUuid::assertValid($correlationId, 'correlationId');

        $properties = [
            'actor_type' => $event->actorType->value,
            'outcome' => $event->outcome->value,
            'failure_reason' => $event->failureReason?->value,
            'ip_address' => $event->ipAddress,
            ...$event->properties,
        ];

        $activity = new AuditActivity;
        $activity->log_name = self::LOG_NAME;
        $activity->description = $event->action;
        $activity->event = null;
        $activity->subject_type = $event->subjectType;
        $activity->subject_id = $event->subjectId;
        $activity->causer_type = $event->actorType === AuditActorType::User
            ? (new User)->getMorphClass()
            : null;
        $activity->causer_id = $event->actorType === AuditActorType::User
            ? $event->actorId
            : null;
        $activity->event_uuid = $event->eventUuid;
        $activity->correlation_id = $correlationId;
        $activity->attribute_changes = null;
        $activity->properties = new Collection($properties);
        $activity->created_at = Carbon::instance($event->occurredAt);
        $activity->updated_at = Carbon::instance($event->occurredAt);

        self::runAuthorizedWrite($activity, fn () => $activity->save());
    }

    private function reportWriteIncident(AuditEventData $event, Throwable $exception): void
    {
        $code = match (true) {
            $exception instanceof AuditConfigurationException,
            $exception instanceof AuditTransactionException => AuditIncidentCode::AuditCorruptionDetected,
            $event->outcome === AuditOutcome::Failure => AuditIncidentCode::AuditFailureEventRecordingFailed,
            default => AuditIncidentCode::AuditWriteFailed,
        };

        try {
            app(AuditIncidentReporter::class)->report(AuditIncident::critical(
                code: $code,
                action: $event->action,
                summary: 'Exception technique : '.class_basename($exception).'.',
                correlationId: $event->correlationId ?? $this->context->current(),
            ));
        } catch (Throwable $alertException) {
            Log::warning('audit_alert_reporter_unavailable', [
                'incident_code' => $code->value,
                'exception_class' => $alertException::class,
            ]);
        }
    }

    private static function runAuthorizedWrite(AuditActivity $activity, Closure $callback): mixed
    {
        $execute = Closure::bind(
            static function (AuditActivity $activity, Closure $callback): mixed {
                AuditWriteScope::begin($activity);

                try {
                    return $callback();
                } finally {
                    AuditWriteScope::end();
                }
            },
            null,
            AuditWriteScope::class,
        );

        return $execute($activity, $callback);
    }
}
