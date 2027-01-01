<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationRequest;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Synthèse technique en lecture seule du registre de notifications.
 */
final class NotificationOperationalStatusService
{
    /**
     * @return array{
     *     requests: int,
     *     attempts: int,
     *     distributions_total: int,
     *     distributions: array<string, int>,
     *     overdue: int,
     *     stale: int,
     *     uncertain: int,
     *     last_maintenance_at: string|null
     * }
     */
    public function snapshot(): array
    {
        $now = Carbon::now();
        $cutoff = $now->copy()->subSeconds($this->staleAfterSeconds());
        $counts = [];

        foreach (NotificationDistributionStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        $groupedCounts = NotificationDistribution::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $total = 0;

        foreach ($groupedCounts as $status => $aggregate) {
            $count = (int) $aggregate;
            $total += $count;
            $statusValue = (string) $status;

            if (array_key_exists($statusValue, $counts)) {
                $counts[$statusValue] = $count;
            }
        }

        $overdue = NotificationDistribution::query()
            ->where(function (Builder $query) use ($now, $cutoff): void {
                $query->where(function (Builder $query) use ($now): void {
                    $query->where('status', NotificationDistributionStatus::RetryPending->value)
                        ->where(function (Builder $query) use ($now): void {
                            $query->whereNull('next_attempt_at')
                                ->orWhere('next_attempt_at', '<=', $now);
                        });
                })->orWhere(function (Builder $query) use ($cutoff): void {
                    $query->where('status', NotificationDistributionStatus::Planned->value)
                        ->where('created_at', '<=', $cutoff);
                });
            })
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('dispatch_reserved_until')
                    ->orWhere('dispatch_reserved_until', '<=', $now);
            })
            ->count();

        $stale = NotificationDistribution::query()
            ->where('status', NotificationDistributionStatus::Processing->value)
            ->whereHas('attempts', function (Builder $query) use ($cutoff): void {
                $query->where('status', NotificationAttemptStatus::Processing->value)
                    ->whereRaw(
                        'COALESCE(notification_attempts.execution_started_at, notification_attempts.started_at) <= ?',
                        [$cutoff],
                    );
            })
            ->count();

        return [
            'requests' => NotificationRequest::query()->count(),
            'attempts' => NotificationAttempt::query()->count(),
            'distributions_total' => $total,
            'distributions' => $counts,
            'overdue' => $overdue,
            'stale' => $stale,
            'uncertain' => $counts[NotificationDistributionStatus::Uncertain->value],
            'last_maintenance_at' => $this->lastMaintenanceAt(),
        ];
    }

    public function recordMaintenanceCycle(?DateTimeInterface $at = null): void
    {
        try {
            $this->cache()->forever(
                $this->cacheKey(),
                Carbon::instance($at ?? now())->toIso8601String(),
            );
        } catch (Throwable) {
            // La trace opérationnelle est best-effort et ne masque jamais un cycle réussi.
        }
    }

    private function lastMaintenanceAt(): ?string
    {
        try {
            $value = $this->cache()->get($this->cacheKey());
        } catch (Throwable) {
            return null;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private function cache(): CacheRepository
    {
        $store = config('notifications.operations.status_cache_store');

        if (is_string($store) && trim($store) !== '') {
            return Cache::store(trim($store));
        }

        return Cache::store();
    }

    private function cacheKey(): string
    {
        $key = config('notifications.operations.last_maintenance_cache_key');

        if (is_string($key) && trim($key) !== '') {
            return trim($key);
        }

        return 'notifications:maintenance:last_cycle';
    }

    private function staleAfterSeconds(): int
    {
        return max(1, (int) config('notifications.reconciliation.stale_after_seconds', 600));
    }
}
