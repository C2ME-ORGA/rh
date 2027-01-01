<?php

namespace App\Shared\Notifications\Support;

use Illuminate\Console\Scheduling\Schedule;

/**
 * Planification exploitation des notifications.
 *
 * Le cycle complet de maintenance couvre déjà l'expiration des retries, la
 * réconciliation stale et le dispatch dû. Les commandes dédiées ne sont donc
 * pas planifiées une seconde fois.
 */
final class NotificationSchedule
{
    public static function register(Schedule $schedule): void
    {
        if (! (bool) config('notifications.schedule.enabled', true)) {
            return;
        }

        $lockStore = self::configuredSharedLockStore();

        if ($lockStore !== null) {
            $schedule->useCache($lockStore);
        }

        $expiresAt = self::overlapExpiresMinutes();
        $onOneServer = (bool) config('notifications.operations.schedule_on_one_server', false)
            && $lockStore !== null;

        self::addCommand(
            $schedule,
            'notifications:maintenance',
            self::cron('notifications.schedule.maintenance_cron', '* * * * *'),
            $expiresAt,
            $onOneServer,
        );

        self::addCommand(
            $schedule,
            'notifications:status',
            self::cron('notifications.schedule.status_cron', '*/15 * * * *'),
            $expiresAt,
            $onOneServer,
        );
    }

    private static function addCommand(
        Schedule $schedule,
        string $command,
        string $cron,
        int $expiresAt,
        bool $onOneServer,
    ): void {
        $event = $schedule->command($command)->cron($cron)->withoutOverlapping($expiresAt);

        if ($onOneServer) {
            $event->onOneServer();
        }
    }

    private static function cron(string $key, string $default): string
    {
        $value = config($key, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    private static function overlapExpiresMinutes(): int
    {
        $raw = config('notifications.operations.schedule_overlap_expires_minutes', 10);

        if (is_int($raw)) {
            return $raw > 0 ? $raw : 10;
        }

        if (! is_string($raw)) {
            return 10;
        }

        $validated = filter_var(
            trim($raw),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        return $validated === false ? 10 : (int) $validated;
    }

    private static function configuredSharedLockStore(): ?string
    {
        $store = config('notifications.operations.schedule_lock_store');

        if (! is_string($store) || trim($store) === '') {
            return null;
        }

        $store = trim($store);
        $stores = config('cache.stores', []);

        if (! is_array($stores)) {
            return null;
        }

        $configuration = $stores[$store] ?? null;

        if (! is_array($configuration)) {
            return null;
        }

        $driver = $configuration['driver'] ?? null;

        return is_string($driver)
            && in_array($driver, ['redis', 'database', 'memcached', 'dynamodb'], true)
            ? $store
            : null;
    }
}
