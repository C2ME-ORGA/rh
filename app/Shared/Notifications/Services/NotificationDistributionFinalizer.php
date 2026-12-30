<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationFailureClassification;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Finalise atomiquement une tentative et sa distribution sous claim token.
 */
final class NotificationDistributionFinalizer
{
    public function markSucceeded(NotificationDistributionClaim $claim, ?string $providerReference = null): void
    {
        try {
            DB::transaction(function () use ($claim, $providerReference): void {
                $now = now();

                $attemptUpdated = NotificationAttempt::query()
                    ->whereKey($claim->attemptId)
                    ->where('distribution_id', $claim->distributionId)
                    ->where('attempt_number', $claim->attemptNumber)
                    ->where('claim_token', $claim->claimToken)
                    ->where('status', NotificationAttemptStatus::Processing->value)
                    ->whereNull('result')
                    ->whereNotNull('execution_started_at')
                    ->update([
                        'status' => NotificationAttemptStatus::Completed->value,
                        'result' => NotificationAttemptResult::Succeeded->value,
                        'completed_at' => $now,
                        'failure_category' => null,
                        'result_code' => null,
                        'result_message' => null,
                        'provider_reference' => $providerReference,
                        'updated_at' => $now,
                    ]);

                if ($attemptUpdated !== 1) {
                    throw new RuntimeException('Transition de tentative impossible.');
                }

                $distributionUpdated = NotificationDistribution::query()
                    ->whereKey($claim->distributionId)
                    ->where('status', NotificationDistributionStatus::Processing->value)
                    ->where('claim_token', $claim->claimToken)
                    ->where('attempt_count', $claim->attemptNumber)
                    ->update([
                        'status' => NotificationDistributionStatus::Succeeded->value,
                        'claim_token' => null,
                        'next_attempt_at' => null,
                        'processed_at' => $now,
                        'updated_at' => $now,
                    ]);

                if ($distributionUpdated !== 1) {
                    throw new RuntimeException('Transition de distribution impossible.');
                }
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }

    public function markFailed(
        NotificationDistributionClaim $claim,
        NotificationFailureClassification $classification,
        ?DateTimeInterface $nextAttemptAt = null,
    ): void {
        if (
            ! in_array(
                $classification->category,
                [
                    NotificationFailureCategory::Temporary,
                    NotificationFailureCategory::Definitive,
                    NotificationFailureCategory::Internal,
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Une classification incertaine ne peut pas être finalisée comme échec.');
        }

        try {
            DB::transaction(function () use ($claim, $classification, $nextAttemptAt): void {
                $now = now();

                $attemptUpdated = NotificationAttempt::query()
                    ->whereKey($claim->attemptId)
                    ->where('distribution_id', $claim->distributionId)
                    ->where('attempt_number', $claim->attemptNumber)
                    ->where('claim_token', $claim->claimToken)
                    ->where('status', NotificationAttemptStatus::Processing->value)
                    ->whereNull('result')
                    ->update([
                        'status' => NotificationAttemptStatus::Completed->value,
                        'result' => NotificationAttemptResult::Failed->value,
                        'completed_at' => $now,
                        'failure_category' => $classification->category->value,
                        'result_code' => $classification->code,
                        'result_message' => $classification->message,
                        'provider_reference' => null,
                        'updated_at' => $now,
                    ]);

                if ($attemptUpdated !== 1) {
                    throw new RuntimeException('Transition de tentative impossible.');
                }

                $retryPending = $nextAttemptAt !== null;

                $distributionUpdated = NotificationDistribution::query()
                    ->whereKey($claim->distributionId)
                    ->where('status', NotificationDistributionStatus::Processing->value)
                    ->where('claim_token', $claim->claimToken)
                    ->where('attempt_count', $claim->attemptNumber)
                    ->update([
                        'status' => $retryPending
                            ? NotificationDistributionStatus::RetryPending->value
                            : NotificationDistributionStatus::DefinitiveFailed->value,
                        'claim_token' => null,
                        'next_attempt_at' => $nextAttemptAt,
                        'processed_at' => $retryPending ? null : $now,
                        'updated_at' => $now,
                    ]);

                if ($distributionUpdated !== 1) {
                    throw new RuntimeException('Transition de distribution impossible.');
                }
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }

    public function markUncertain(
        NotificationDistributionClaim $claim,
        string $resultCode,
        string $resultMessage,
    ): void {
        try {
            DB::transaction(function () use ($claim, $resultCode, $resultMessage): void {
                $now = now();

                $attemptUpdated = NotificationAttempt::query()
                    ->whereKey($claim->attemptId)
                    ->where('distribution_id', $claim->distributionId)
                    ->where('attempt_number', $claim->attemptNumber)
                    ->where('claim_token', $claim->claimToken)
                    ->where('status', NotificationAttemptStatus::Processing->value)
                    ->whereNull('result')
                    ->update([
                        'status' => NotificationAttemptStatus::Completed->value,
                        'result' => NotificationAttemptResult::Uncertain->value,
                        'completed_at' => $now,
                        'failure_category' => NotificationFailureCategory::Uncertain->value,
                        'result_code' => $resultCode,
                        'result_message' => $resultMessage,
                        'provider_reference' => null,
                        'updated_at' => $now,
                    ]);

                if ($attemptUpdated !== 1) {
                    throw new RuntimeException('Transition de tentative impossible.');
                }

                $distributionUpdated = NotificationDistribution::query()
                    ->whereKey($claim->distributionId)
                    ->where('status', NotificationDistributionStatus::Processing->value)
                    ->where('claim_token', $claim->claimToken)
                    ->where('attempt_count', $claim->attemptNumber)
                    ->update([
                        'status' => NotificationDistributionStatus::Uncertain->value,
                        'claim_token' => null,
                        'next_attempt_at' => null,
                        'processed_at' => null,
                        'updated_at' => $now,
                    ]);

                if ($distributionUpdated !== 1) {
                    throw new RuntimeException('Transition de distribution impossible.');
                }
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }
}
