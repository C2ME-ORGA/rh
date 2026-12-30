<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Revendique atomiquement une distribution planifiée pour un seul worker.
 */
final class NotificationDistributionClaimer
{
    public function claim(string $distributionId): ?NotificationDistributionClaim
    {
        try {
            return DB::transaction(function () use ($distributionId): ?NotificationDistributionClaim {
                $now = now();

                $distribution = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $distribution instanceof NotificationDistribution
                    || $distribution->status !== NotificationDistributionStatus::Planned
                ) {
                    return null;
                }

                $attemptNumber = $distribution->attempt_count + 1;

                $updated = NotificationDistribution::query()
                    ->whereKey($distribution->id)
                    ->where('status', NotificationDistributionStatus::Planned->value)
                    ->where('attempt_count', $distribution->attempt_count)
                    ->update([
                        'status' => NotificationDistributionStatus::Processing->value,
                        'attempt_count' => $attemptNumber,
                        'last_attempt_at' => $now,
                        'updated_at' => $now,
                    ]);

                if ($updated !== 1) {
                    return null;
                }

                $attemptId = (string) Str::uuid();

                NotificationAttempt::query()->create([
                    'id' => $attemptId,
                    'distribution_id' => $distribution->id,
                    'attempt_number' => $attemptNumber,
                    'status' => NotificationAttemptStatus::Processing,
                    'result' => null,
                    'started_at' => $now,
                ]);

                return new NotificationDistributionClaim(
                    distributionId: $distribution->id,
                    notificationRequestId: $distribution->notification_request_id,
                    channel: $distribution->channel,
                    attemptId: $attemptId,
                    attemptNumber: $attemptNumber,
                );
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }
}
