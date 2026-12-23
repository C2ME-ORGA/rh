<?php

namespace App\Shared\Audit\Data;

use App\Shared\Audit\Enums\AuditAlertState;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Enums\AuditIncidentSeverity;
use App\Shared\Audit\Support\AuditIncidentSanitizer;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final readonly class AuditIncident
{
    public AuditIncidentCode $code;

    public AuditIncidentSeverity $severity;

    public AuditAlertState $state;

    public string $nature;

    public ?string $action;

    public string $environment;

    public ?string $correlationId;

    public CarbonImmutable $occurredAt;

    public string $summary;

    public function __construct(
        AuditIncidentCode $code,
        ?AuditIncidentSeverity $severity = null,
        AuditAlertState $state = AuditAlertState::Degraded,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
        ?string $environment = null,
        ?DateTimeInterface $occurredAt = null,
    ) {
        $this->code = $code;
        $this->severity = $severity ?? $code->severity();
        $this->state = $state;
        $this->nature = $code->nature();
        $this->action = AuditIncidentSanitizer::action($action);
        $this->environment = AuditIncidentSanitizer::environment($environment);
        $this->correlationId = AuditIncidentSanitizer::correlationId($correlationId);
        $this->occurredAt = $occurredAt instanceof CarbonImmutable
            ? $occurredAt
            : ($occurredAt === null
                ? CarbonImmutable::now()
                : CarbonImmutable::instance($occurredAt));
        $this->summary = AuditIncidentSanitizer::summary($summary, $code);
    }

    public static function critical(
        AuditIncidentCode $code,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
        ?string $environment = null,
        ?DateTimeInterface $occurredAt = null,
    ): self {
        return new self(
            code: $code,
            severity: AuditIncidentSeverity::Critical,
            state: AuditAlertState::Degraded,
            action: $action,
            summary: $summary,
            correlationId: $correlationId,
            environment: $environment,
            occurredAt: $occurredAt,
        );
    }

    public static function warning(
        AuditIncidentCode $code,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
        ?string $environment = null,
        ?DateTimeInterface $occurredAt = null,
    ): self {
        return new self(
            code: $code,
            severity: AuditIncidentSeverity::Warning,
            state: AuditAlertState::Degraded,
            action: $action,
            summary: $summary,
            correlationId: $correlationId,
            environment: $environment,
            occurredAt: $occurredAt,
        );
    }

    public static function restored(
        AuditIncidentCode $code,
        ?string $action = null,
        ?string $summary = null,
        ?string $correlationId = null,
        ?string $environment = null,
        ?DateTimeInterface $occurredAt = null,
    ): self {
        return new self(
            code: $code,
            state: AuditAlertState::Restored,
            action: $action,
            summary: $summary,
            correlationId: $correlationId,
            environment: $environment,
            occurredAt: $occurredAt,
        );
    }

    public function withCorrelationId(?string $correlationId): self
    {
        $sanitized = AuditIncidentSanitizer::correlationId($correlationId);

        if ($sanitized === $this->correlationId) {
            return $this;
        }

        return new self(
            code: $this->code,
            severity: $this->severity,
            state: $this->state,
            action: $this->action,
            summary: $this->summary,
            correlationId: $sanitized,
            environment: $this->environment,
            occurredAt: $this->occurredAt,
        );
    }

    public function withState(AuditAlertState $state): self
    {
        return new self(
            code: $this->code,
            severity: $this->severity,
            state: $state,
            action: $this->action,
            summary: $this->summary,
            correlationId: $this->correlationId,
            environment: $this->environment,
            occurredAt: $this->occurredAt,
        );
    }
}
