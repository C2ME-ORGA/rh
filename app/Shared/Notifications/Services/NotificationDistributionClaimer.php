<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Revendique atomiquement une distribution éligible pour un seul worker.
 */
final class NotificationDistributionClaimer
{
    public function __construct(
        private readonly NotificationRetryPolicy $retryPolicy,
    ) {}

    public function claim(string $distributionId): ?NotificationDistributionClaim
    {
        try {
            return DB::transaction(function () use ($distributionId): ?NotificationDistributionClaim {
                $now = now();

                $distribution = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->lockForUpdate()
                    ->first();

                if (! $distribution instanceof NotificationDistribution) {
                    return null;
                }

                if ($distribution->status === NotificationDistributionStatus::RetryPending) {
                    if (
                        $distribution->next_attempt_at === null
                        || $distribution->next_attempt_at->getTimestamp() > $now->getTimestamp()
                    ) {
                        return null;
                    }

                    $createdAt = $distribution->created_at;

                    if (
                        ! $createdAt instanceof DateTimeInterface
                        || ! $this->retryPolicy->canScheduleAttempt(
                            $distribution->attempt_count,
                            $createdAt,
                            $now,
                        )
                    ) {
                        return null;
                    }
                } elseif ($distribution->status !== NotificationDistributionStatus::Planned) {
                    return null;
                }

                if ($distribution->claim_token !== null) {
                    return null;
                }

                $sourceStatus = $distribution->status->value;
                $attemptNumber = $distribution->attempt_count + 1;
                $claimToken = (string) Str::uuid();

                $updated = NotificationDistribution::query()
                    ->whereKey($distribution->id)
                    ->where('status', $sourceStatus)
                    ->where('attempt_count', $distribution->attempt_count)
                    ->whereNull('claim_token')
                    ->update([
                        'status' => NotificationDistributionStatus::Processing->value,
                        'claim_token' => $claimToken,
                        'attempt_count' => $attemptNumber,
                        'last_attempt_at' => $now,
                        'next_attempt_at' => null,
                        'dispatch_reserved_until' => null,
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
                    'claim_token' => $claimToken,
                    'started_at' => $now,
                    'execution_started_at' => null,
                ]);

                $createdAt = $distribution->created_at;

                if (! $createdAt instanceof DateTimeInterface) {
                    throw new RuntimeException('Date de création de distribution absente.');
                }

                return new NotificationDistributionClaim(
                    distributionId: $distribution->id,
                    notificationRequestId: $distribution->notification_request_id,
                    channel: $distribution->channel,
                    attemptId: $attemptId,
                    attemptNumber: $attemptNumber,
                    claimToken: $claimToken,
                    distributionCreatedAt: DateTimeImmutable::createFromInterface($createdAt),
                );
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }
}
