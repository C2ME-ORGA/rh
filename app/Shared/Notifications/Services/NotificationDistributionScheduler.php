<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationDistribution;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Réserve atomiquement l'émission d'un job et récupère les distributions
 * dont le job initial ou différé n'a pas été émis.
 */
final class NotificationDistributionScheduler
{
    public function schedulePlanned(string $distributionId): bool
    {
        $reserved = $this->reservePlanned($distributionId);

        if (! $reserved) {
            return false;
        }

        $this->dispatchJob($distributionId, null);

        return true;
    }

    public function scheduleRetry(string $distributionId, DateTimeInterface $nextAttemptAt): bool
    {
        $reserved = $this->reserveRetry($distributionId, $nextAttemptAt);

        if (! $reserved) {
            return false;
        }

        $this->dispatchJob($distributionId, $nextAttemptAt);

        return true;
    }

    public function dispatchDue(?int $limit = null): int
    {
        try {
            $limit ??= max(1, (int) config('notifications.reconciliation.batch_size', 100));
            $now = now();

            $ids = NotificationDistribution::query()
                ->where(function ($query) use ($now): void {
                    $query->where('status', NotificationDistributionStatus::Planned->value)
                        ->orWhere(function ($query) use ($now): void {
                            $query->where('status', NotificationDistributionStatus::RetryPending->value)
                                ->where('next_attempt_at', '<=', $now);
                        });
                })
                ->where(function ($query) use ($now): void {
                    $query->whereNull('dispatch_reserved_until')
                        ->orWhere('dispatch_reserved_until', '<=', $now);
                })
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id');

            $dispatched = 0;

            foreach ($ids as $id) {
                $distribution = NotificationDistribution::query()->find($id);

                if (! $distribution instanceof NotificationDistribution) {
                    continue;
                }

                if ($distribution->status === NotificationDistributionStatus::Planned) {
                    if ($this->schedulePlanned($distribution->id)) {
                        $dispatched++;
                    }

                    continue;
                }

                if (
                    $distribution->status === NotificationDistributionStatus::RetryPending
                    && $distribution->next_attempt_at !== null
                    && $distribution->next_attempt_at->getTimestamp() <= now()->getTimestamp()
                    && $this->scheduleRetry($distribution->id, $distribution->next_attempt_at)
                ) {
                    $dispatched++;
                }
            }

            return $dispatched;
        } catch (Throwable) {
            throw new RuntimeException(NotificationMaintenanceService::UNAVAILABLE_MESSAGE);
        }
    }

    private function reservePlanned(string $distributionId): bool
    {
        try {
            return DB::transaction(function () use ($distributionId): bool {
                $now = now();
                $distribution = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $distribution instanceof NotificationDistribution
                    || $distribution->status !== NotificationDistributionStatus::Planned
                    || $distribution->claim_token !== null
                    || $this->reservationActive($distribution->dispatch_reserved_until, $now)
                ) {
                    return false;
                }

                $updated = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->where('status', NotificationDistributionStatus::Planned->value)
                    ->whereNull('claim_token')
                    ->where(function ($query) use ($now): void {
                        $query->whereNull('dispatch_reserved_until')
                            ->orWhere('dispatch_reserved_until', '<=', $now);
                    })
                    ->update([
                        'dispatch_reserved_until' => $now->copy()->addSeconds($this->reservationSeconds()),
                        'last_dispatched_at' => $now,
                        'dispatch_count' => DB::raw('dispatch_count + 1'),
                        'updated_at' => $now,
                    ]);

                return $updated === 1;
            });
        } catch (Throwable) {
            throw new RuntimeException('Le dispatch de la notification est indisponible.');
        }
    }

    private function reserveRetry(string $distributionId, DateTimeInterface $nextAttemptAt): bool
    {
        try {
            return DB::transaction(function () use ($distributionId, $nextAttemptAt): bool {
                $now = now();
                $distribution = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $distribution instanceof NotificationDistribution
                    || $distribution->status !== NotificationDistributionStatus::RetryPending
                    || $distribution->claim_token !== null
                    || $distribution->next_attempt_at === null
                    || $this->reservationActive($distribution->dispatch_reserved_until, $now)
                ) {
                    return false;
                }

                $base = $nextAttemptAt->getTimestamp() > $now->getTimestamp()
                    ? $nextAttemptAt
                    : $now;
                $reservedUntil = CarbonImmutable::instance($base)
                    ->addSeconds($this->reservationSeconds());

                $updated = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->where('status', NotificationDistributionStatus::RetryPending->value)
                    ->whereNull('claim_token')
                    ->whereNotNull('next_attempt_at')
                    ->where(function ($query) use ($now): void {
                        $query->whereNull('dispatch_reserved_until')
                            ->orWhere('dispatch_reserved_until', '<=', $now);
                    })
                    ->update([
                        'dispatch_reserved_until' => $reservedUntil,
                        'last_dispatched_at' => $now,
                        'dispatch_count' => DB::raw('dispatch_count + 1'),
                        'updated_at' => $now,
                    ]);

                return $updated === 1;
            });
        } catch (Throwable) {
            throw new RuntimeException('Le dispatch de la notification est indisponible.');
        }
    }

    private function dispatchJob(string $distributionId, ?DateTimeInterface $availableAt): void
    {
        try {
            $job = new SendNotificationDistribution($distributionId);
            $now = now();

            if ($availableAt !== null && $availableAt->getTimestamp() > $now->getTimestamp()) {
                $job->delay(max(1, $availableAt->getTimestamp() - $now->getTimestamp()));
            }

            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable) {
            $this->releaseReservation($distributionId);

            throw new RuntimeException('La distribution de la notification a échoué.');
        }
    }

    private function releaseReservation(string $distributionId): void
    {
        try {
            NotificationDistribution::query()
                ->whereKey($distributionId)
                ->whereNull('claim_token')
                ->whereIn('status', [
                    NotificationDistributionStatus::Planned->value,
                    NotificationDistributionStatus::RetryPending->value,
                ])
                ->update([
                    'dispatch_reserved_until' => null,
                    'updated_at' => now(),
                ]);
        } catch (Throwable) {
            // La réservation expirera naturellement et la maintenance la reprendra.
        }
    }

    private function reservationActive(mixed $reservedUntil, DateTimeInterface $now): bool
    {
        if (! $reservedUntil instanceof DateTimeInterface) {
            return false;
        }

        return $reservedUntil->getTimestamp() > $now->getTimestamp();
    }

    private function reservationSeconds(): int
    {
        return max(1, (int) config('notifications.dispatch.reservation_seconds', 900));
    }
}
