<?php

namespace App\Shared\Audit\Alerts;

use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditAlertState;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class AuditAlertDeduplicator
{
    public const int DEFAULT_REMINDER_SECONDS = 900;

    public function logicalKey(AuditIncident $incident): string
    {
        return sprintf(
            'audit-alert:%s:%s:%s',
            $incident->environment,
            $incident->code->value,
            $incident->action ?? 'system',
        );
    }

    /**
     * Décide atomiquement si une alerte doit être envoyée et met à jour
     * l'état de déduplication dans le même verrou.
     *
     * @throws RuntimeException si le store de déduplication n'est pas disponible.
     */
    public function shouldNotify(AuditIncident $incident): bool
    {
        $storeName = (string) config('audit.alerts.dedup_store', 'redis');
        $store = Cache::store($storeName);

        if (! $store instanceof CacheRepository) {
            throw new RuntimeException("Le store de déduplication {$storeName} est invalide.");
        }

        $lockStore = $store->getStore();

        if (! $lockStore instanceof LockProvider) {
            throw new RuntimeException("Le store de déduplication {$storeName} ne supporte pas les verrous atomiques.");
        }

        $lock = $lockStore->lock($this->logicalKey($incident).':lock', 10);

        return $lock->block(3, fn (): bool => $this->decide($store, $incident));
    }

    private function decide(CacheRepository $store, AuditIncident $incident): bool
    {
        $key = $this->logicalKey($incident);
        $now = CarbonImmutable::now()->getTimestamp();
        $state = $store->get($key);
        $state = is_array($state) ? $state : null;

        if ($incident->state === AuditAlertState::Restored) {
            if ($state === null || ($state['state'] ?? null) === AuditAlertState::Restored->value) {
                if ($state !== null) {
                    $this->touchSeen($store, $key, $state, $now);
                }

                return false;
            }

            $this->writeState($store, $key, $incident, $now);

            return true;
        }

        if ($state === null || ($state['state'] ?? null) === AuditAlertState::Restored->value) {
            $this->writeState($store, $key, $incident, $now);

            return true;
        }

        if (
            ($state['severity'] ?? null) !== $incident->severity->value
            || ($state['nature'] ?? null) !== $incident->nature
        ) {
            $this->writeState($store, $key, $incident, $now);

            return true;
        }

        $lastNotifiedAt = $this->integerState($state, 'last_notified_at');
        $reminderSeconds = max(60, (int) config('audit.alerts.reminder_seconds', self::DEFAULT_REMINDER_SECONDS));

        if ($lastNotifiedAt === null || $now - $lastNotifiedAt >= $reminderSeconds) {
            $this->writeState($store, $key, $incident, $now);

            return true;
        }

        $this->touchSeen($store, $key, $state, $now);

        return false;
    }

    private function writeState(CacheRepository $store, string $key, AuditIncident $incident, int $now): void
    {
        $store->forever($key, [
            'severity' => $incident->severity->value,
            'nature' => $incident->nature,
            'state' => $incident->state->value,
            'last_notified_at' => $now,
            'last_seen_at' => $now,
        ]);
    }

    /**
     * @param  array<mixed>  $state
     */
    private function touchSeen(CacheRepository $store, string $key, array $state, int $now): void
    {
        $state['last_seen_at'] = $now;

        $store->forever($key, $state);
    }

    /**
     * @param  array<mixed>  $state
     */
    private function integerState(array $state, string $key): ?int
    {
        $value = $state[$key] ?? null;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }
}
