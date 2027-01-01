<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Marque atomiquement le début d'exécution d'une tentative sous son claim token.
 */
final class NotificationDistributionExecutionGuard
{
    public function markExecutionStarted(NotificationDistributionClaim $claim): bool
    {
        try {
            return DB::transaction(function () use ($claim): bool {
                $now = now();
                $distribution = NotificationDistribution::query()
                    ->whereKey($claim->distributionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $distribution instanceof NotificationDistribution
                    || $distribution->status !== NotificationDistributionStatus::Processing
                    || ! is_string($distribution->claim_token)
                    || ! hash_equals($distribution->claim_token, $claim->claimToken)
                    || $distribution->attempt_count !== $claim->attemptNumber
                ) {
                    return false;
                }

                $attempt = NotificationAttempt::query()
                    ->whereKey($claim->attemptId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $attempt instanceof NotificationAttempt
                    || $attempt->distribution_id !== $claim->distributionId
                    || $attempt->attempt_number !== $claim->attemptNumber
                    || ! is_string($attempt->claim_token)
                    || ! hash_equals($attempt->claim_token, $claim->claimToken)
                    || $attempt->status !== NotificationAttemptStatus::Processing
                    || $attempt->result !== null
                    || $attempt->execution_started_at !== null
                ) {
                    return false;
                }

                $updated = NotificationAttempt::query()
                    ->whereKey($claim->attemptId)
                    ->where('distribution_id', $claim->distributionId)
                    ->where('claim_token', $claim->claimToken)
                    ->where('status', NotificationAttemptStatus::Processing->value)
                    ->whereNull('result')
                    ->whereNull('execution_started_at')
                    ->update([
                        'execution_started_at' => $now,
                        'updated_at' => $now,
                    ]);

                return $updated === 1;
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }
}
