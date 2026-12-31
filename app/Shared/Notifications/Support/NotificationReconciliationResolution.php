<?php

namespace App\Shared\Notifications\Support;

use DateTimeImmutable;

final readonly class NotificationReconciliationResolution
{
    public const int MAX_ACTOR_TYPE_LENGTH = 32;

    public const int MAX_ACTOR_ID_LENGTH = 64;

    public const int MAX_EVIDENCE_REFERENCE_LENGTH = 255;

    public const int MAX_WORKER_QUIESCENCE_REFERENCE_LENGTH = 255;

    public const int MAX_JUSTIFICATION_LENGTH = 2000;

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
