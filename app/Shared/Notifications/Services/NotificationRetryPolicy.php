<?php

namespace App\Shared\Notifications\Services;

use DateTimeImmutable;
use DateTimeInterface;

final class NotificationRetryPolicy
{
    public function maxAttempts(): int
    {
        return max(1, (int) config('notifications.retry.max_attempts', 8));
    }

    public function maxAgeSeconds(): int
    {
        return max(1, (int) config('notifications.retry.max_age_seconds', 86400));
    }

    public function delayForAttempt(string $distributionId, int $attemptNumber): int
    {
        $base = max(1, (int) config('notifications.retry.base_delay_seconds', 60));
        $multiplier = max(1.0, (float) config('notifications.retry.multiplier', 2));
        $maxDelay = max($base, (int) config('notifications.retry.max_delay_seconds', 3600));
        $jitterRatio = min(1.0, max(0.0, (float) config('notifications.retry.jitter_ratio', 0.25)));

        $raw = min($maxDelay, $base * ($multiplier ** max(0, $attemptNumber - 1)));

        $hash = substr(
            hash('sha256', "notification-retry-delay|{$distributionId}|{$attemptNumber}"),
            0,
            8,
        );
        $fraction = hexdec($hash) / 0xFFFFFFFF;
        $jitter = $fraction * $jitterRatio;

        return min($maxDelay, (int) round($raw * (1 + $jitter)));
    }

    public function nextAttemptAt(
        string $distributionId,
        int $attemptNumber,
        DateTimeInterface $distributionCreatedAt,
        ?DateTimeInterface $now = null,
    ): ?DateTimeImmutable {
        if ($attemptNumber >= $this->maxAttempts()) {
            return null;
        }

        $current = DateTimeImmutable::createFromInterface($now ?? now());
        $delay = $this->delayForAttempt($distributionId, $attemptNumber);
        $next = $current->modify("+{$delay} seconds");

        $created = DateTimeImmutable::createFromInterface($distributionCreatedAt);
        $expiresAt = $created->modify('+'.$this->maxAgeSeconds().' seconds');

        if ($next->getTimestamp() > $expiresAt->getTimestamp()) {
            return null;
        }

        return $next;
    }

    public function canScheduleAttempt(int $attemptCount, DateTimeInterface $createdAt, ?DateTimeInterface $now = null): bool
    {
        if ($attemptCount >= $this->maxAttempts()) {
            return false;
        }

        $current = DateTimeImmutable::createFromInterface($now ?? now());
        $created = DateTimeImmutable::createFromInterface($createdAt);

        return $current->getTimestamp() <= ($created->getTimestamp() + $this->maxAgeSeconds());
    }
}
