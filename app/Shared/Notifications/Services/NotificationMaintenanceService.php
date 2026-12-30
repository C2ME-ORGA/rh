<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationDistribution;
use Illuminate\Support\Facades\DB;

/**
 * Point d'entrée borné pour la maintenance des distributions.
 */
final class NotificationMaintenanceService
{
    public function __construct(
        private readonly NotificationDistributionScheduler $scheduler,
        private readonly NotificationReconciliationService $reconciliationService,
        private readonly NotificationRetryPolicy $retryPolicy,
    ) {}

    /**
     * @return array{expired: int, dispatched: int, reconciled: int}
     */
    public function run(?int $limit = null): array
    {
        $limit ??= max(1, (int) config('notifications.reconciliation.batch_size', 100));

        return [
            'expired' => $this->expireExhaustedRetries($limit),
            'reconciled' => $this->reconciliationService->reconcileStaleProcessing($limit),
            'dispatched' => $this->scheduler->dispatchDue($limit),
        ];
    }

    public function expireExhaustedRetries(?int $limit = null): int
    {
        $limit ??= max(1, (int) config('notifications.reconciliation.batch_size', 100));
        $now = now();
        $expireBefore = $now->copy()->subSeconds($this->retryPolicy->maxAgeSeconds());

        $ids = NotificationDistribution::query()
            ->where('status', NotificationDistributionStatus::RetryPending->value)
            ->whereNull('claim_token')
            ->where(function ($query) use ($expireBefore): void {
                $query->where('attempt_count', '>=', $this->retryPolicy->maxAttempts())
                    ->orWhere('created_at', '<=', $expireBefore);
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $expired = 0;

        foreach ($ids as $id) {
            $updated = DB::transaction(function () use ($id, $now): int {
                return NotificationDistribution::query()
                    ->whereKey($id)
                    ->where('status', NotificationDistributionStatus::RetryPending->value)
                    ->whereNull('claim_token')
                    ->update([
                        'status' => NotificationDistributionStatus::DefinitiveFailed->value,
                        'next_attempt_at' => null,
                        'processed_at' => $now,
                        'updated_at' => $now,
                    ]);
            });

            if ($updated === 1) {
                $expired++;
            }
        }

        return $expired;
    }
}
