<?php

namespace App\Shared\Notifications\Support;

use App\Shared\Notifications\Enums\NotificationChannel;
use DateTimeImmutable;

/**
 * Contexte technique d'une distribution revendiquée par un worker.
 */
final readonly class NotificationDistributionClaim
{
    public function __construct(
        public string $distributionId,
        public string $notificationRequestId,
        public NotificationChannel $channel,
        public string $attemptId,
        public int $attemptNumber,
        public string $claimToken,
        public DateTimeImmutable $distributionCreatedAt,
    ) {}
}
