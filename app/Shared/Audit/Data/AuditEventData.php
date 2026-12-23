<?php

namespace App\Shared\Audit\Data;

use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Support\AuditAction;
use App\Shared\Audit\Support\AuditEventValidator;
use App\Shared\Audit\Support\AuditMetadata;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class AuditEventData
{
    public string $eventUuid;

    public CarbonImmutable $occurredAt;

    /**
     * @var array<string, scalar|null>
     */
    public array $properties;

    /**
     * @param  array<mixed>  $properties
     */
    public function __construct(
        public string $action,
        public AuditActorType $actorType,
        public ?int $actorId = null,
        public ?string $subjectType = null,
        public ?int $subjectId = null,
        public AuditOutcome $outcome = AuditOutcome::Success,
        public ?AuditFailureReason $failureReason = null,
        public ?string $ipAddress = null,
        public ?string $correlationId = null,
        ?string $eventUuid = null,
        ?DateTimeInterface $occurredAt = null,
        array $properties = [],
    ) {
        AuditAction::assertValid($action);

        AuditEventValidator::assertActor($actorType, $actorId);
        AuditEventValidator::assertSubject($subjectType, $subjectId);
        AuditEventValidator::assertOutcome($outcome, $failureReason);
        AuditEventValidator::assertIpAddress($ipAddress);

        if ($correlationId !== null) {
            AuditUuid::assertValid($correlationId, 'correlationId');
        }

        $this->eventUuid = $eventUuid ?? AuditUuid::generate();
        AuditUuid::assertValid($this->eventUuid, 'eventUuid');

        $this->occurredAt = CarbonImmutable::instance($occurredAt ?? new DateTimeImmutable);
        AuditEventValidator::assertOccurredAt($this->occurredAt);

        $this->properties = AuditMetadata::sanitize($properties);
    }
}
