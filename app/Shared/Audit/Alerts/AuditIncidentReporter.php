<?php

namespace App\Shared\Audit\Alerts;

use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Support\AuditContext;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AuditIncidentReporter
{
    public function __construct(
        private readonly AuditAlertGuard $guard,
        private readonly AuditAlertDeduplicator $deduplicator,
        private readonly AuditAlertRecipientResolver $recipients,
        private readonly AuditAlertMailer $mailer,
        private readonly AuditIncidentSecondaryNotifier $secondaryNotifier,
        private readonly AuditContext $context,
    ) {}

    public function report(AuditIncident $incident): void
    {
        $incident = $this->withCorrelationId($incident);

        try {
            $this->guard->run(function () use ($incident): void {
                $this->dispatch($incident);
            });
        } catch (Throwable $exception) {
            $this->logTechnicalWarning('audit_alert_dispatch_failed', $incident, $exception);
        }
    }

    public function reportCritical(
        AuditIncidentCode $code,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
    ): void {
        $this->report(AuditIncident::critical(
            code: $code,
            action: $action,
            summary: $summary,
            correlationId: $correlationId,
        ));
    }

    public function reportWarning(
        AuditIncidentCode $code,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
    ): void {
        $this->report(AuditIncident::warning(
            code: $code,
            action: $action,
            summary: $summary,
            correlationId: $correlationId,
        ));
    }

    public function reportRestored(
        AuditIncidentCode $code,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
    ): void {
        $this->report(AuditIncident::restored(
            code: $code,
            action: $action,
            summary: $summary,
            correlationId: $correlationId,
        ));
    }

    private function withCorrelationId(AuditIncident $incident): AuditIncident
    {
        if ($incident->correlationId !== null) {
            return $incident;
        }

        $correlationId = $this->context->current();

        return $correlationId === null
            ? $incident
            : $incident->withCorrelationId($correlationId);
    }

    private function dispatch(AuditIncident $incident): void
    {
        $deduplicationAvailable = true;
        $shouldNotify = true;

        try {
            $shouldNotify = $this->deduplicator->shouldNotify($incident);
        } catch (Throwable $exception) {
            $deduplicationAvailable = false;
            $this->logTechnicalWarning('audit_alert_deduplication_unavailable', $incident, $exception);
        }

        if (! $shouldNotify) {
            return;
        }

        [$recipients, $databaseAvailable] = $this->resolveRecipients($deduplicationAvailable);

        if ($recipients === []) {
            $this->logTechnicalWarning(AuditIncidentCode::AlertNoRecipient->value, $incident);
        }

        foreach ($recipients as $recipient) {
            try {
                $this->mailer->send($incident, $recipient);
            } catch (Throwable $exception) {
                $this->logTechnicalWarning(AuditIncidentCode::AlertMailDeliveryFailed->value, $incident, $exception);
            }
        }

        if ($deduplicationAvailable && $databaseAvailable) {
            try {
                $this->secondaryNotifier->notify($incident);
            } catch (Throwable $exception) {
                $this->logTechnicalWarning(
                    AuditIncidentCode::AlertSecondaryChannelUnavailable->value,
                    $incident,
                    $exception,
                );
            }
        }
    }

    /**
     * @return array{0: list<string>, 1: bool}
     */
    private function resolveRecipients(bool $deduplicationAvailable): array
    {
        if ($deduplicationAvailable) {
            $resolution = $this->recipients->resolveDetails();

            return [$resolution['recipients'], $resolution['database_available']];
        }

        $fallback = $this->recipients->fallbackRecipients();

        if ($fallback !== []) {
            return [$fallback, false];
        }

        $resolution = $this->recipients->resolveDetails();

        return [$resolution['recipients'], $resolution['database_available']];
    }

    private function logTechnicalWarning(string $code, AuditIncident $incident, ?Throwable $exception = null): void
    {
        $context = [
            'incident_code' => $incident->code->value,
            'severity' => $incident->severity->value,
            'environment' => $incident->environment,
            'action' => $incident->action,
            'state' => $incident->state->value,
        ];

        if ($incident->correlationId !== null) {
            $context['correlation_id'] = $incident->correlationId;
        }

        if ($exception !== null) {
            $context['exception_class'] = $exception::class;
        }

        Log::warning($code, $context);
    }
}
