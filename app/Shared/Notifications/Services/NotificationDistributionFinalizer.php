<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Finalise atomiquement une tentative et l'état de sa distribution.
 */
final class NotificationDistributionFinalizer
{
    public const string FAILURE_CODE = 'channel_execution_failed';

    public const string FAILURE_MESSAGE = 'L’exécution du canal de notification a échoué.';

    public function markSucceeded(NotificationDistributionClaim $claim): void
    {
        $this->complete(
            claim: $claim,
            distributionStatus: NotificationDistributionStatus::Succeeded,
            attemptResult: NotificationAttemptResult::Succeeded,
            resultCode: null,
            resultMessage: null,
            processed: true,
        );
    }

    public function markFailed(NotificationDistributionClaim $claim): void
    {
        $this->complete(
            claim: $claim,
            distributionStatus: NotificationDistributionStatus::RetryPending,
            attemptResult: NotificationAttemptResult::Failed,
            resultCode: self::FAILURE_CODE,
            resultMessage: self::FAILURE_MESSAGE,
            processed: false,
        );
    }

    private function complete(
        NotificationDistributionClaim $claim,
        NotificationDistributionStatus $distributionStatus,
        NotificationAttemptResult $attemptResult,
        ?string $resultCode,
        ?string $resultMessage,
        bool $processed,
    ): void {
        try {
            DB::transaction(function () use (
                $claim,
                $distributionStatus,
                $attemptResult,
                $resultCode,
                $resultMessage,
                $processed,
            ): void {
                $now = now();

                $attemptUpdated = NotificationAttempt::query()
                    ->whereKey($claim->attemptId)
                    ->where('distribution_id', $claim->distributionId)
                    ->where('attempt_number', $claim->attemptNumber)
                    ->where('status', NotificationAttemptStatus::Processing->value)
                    ->whereNull('result')
                    ->update([
                        'status' => NotificationAttemptStatus::Completed->value,
                        'result' => $attemptResult->value,
                        'completed_at' => $now,
                        'result_code' => $resultCode,
                        'result_message' => $resultMessage,
                        'updated_at' => $now,
                    ]);

                if ($attemptUpdated !== 1) {
                    throw new RuntimeException('Transition de tentative impossible.');
                }

                $distributionUpdate = [
                    'status' => $distributionStatus->value,
                    'updated_at' => $now,
                ];

                if ($processed) {
                    $distributionUpdate['processed_at'] = $now;
                }

                $distributionUpdated = NotificationDistribution::query()
                    ->whereKey($claim->distributionId)
                    ->where('status', NotificationDistributionStatus::Processing->value)
                    ->where('attempt_count', $claim->attemptNumber)
                    ->update($distributionUpdate);

                if ($distributionUpdated !== 1) {
                    throw new RuntimeException('Transition de distribution impossible.');
                }
            });
        } catch (Throwable) {
            throw new RuntimeException('Le traitement de la notification est indisponible.');
        }
    }
}
