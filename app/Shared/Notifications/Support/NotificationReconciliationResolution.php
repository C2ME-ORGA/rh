<?php

namespace App\Shared\Notifications\Support;

use DateTimeImmutable;

final readonly class NotificationReconciliationResolution
{
    public function __construct(
        public NotificationReconciliationDecision $decision,
        public string $actorType,
        public string $actorId,
        public string $justification,
        public ?string $evidenceReference,
        public ?string $workerQuiescenceReference = null,
        public ?DateTimeImmutable $workerQuiescenceConfirmedAt = null,
    ) {}
}
