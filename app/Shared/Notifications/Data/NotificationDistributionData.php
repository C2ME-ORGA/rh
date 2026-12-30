<?php

namespace App\Shared\Notifications\Data;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class NotificationDistributionData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        public string $distributionId,
        public NotificationChannel $channel,
        public NotificationDistributionStatus $status,
        public int $attempts,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastAttemptAt = null,
        public ?DateTimeImmutable $processedAt = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $distributionId) !== 1) {
            throw new InvalidArgumentException('L\'identifiant de distribution doit être un UUID valide.');
        }

        if ($attempts < 0) {
            throw new InvalidArgumentException('Le nombre de tentatives ne peut pas être négatif.');
        }
    }
}
