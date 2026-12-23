<?php

namespace App\Shared\Audit\Data;

use Carbon\CarbonImmutable;

final readonly class AuditEventSummary
{
    public function __construct(
        public int $id,
        public string $eventUuid,
        public string $action,
        public ?string $actorType,
        public ?int $actorId,
        public ?string $subjectType,
        public ?int $subjectId,
        public ?string $outcome,
        public ?string $failureReason,
        public string $correlationId,
        public ?CarbonImmutable $occurredAt,
    ) {}
}
