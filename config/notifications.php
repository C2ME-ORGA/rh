<?php

$reconciliationBatchSize = 100;
$maxBatchSize = filter_var(
    env('NOTIFICATIONS_MAINTENANCE_MAX_BATCH_SIZE', 1000),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]],
);

if ($maxBatchSize === false || $maxBatchSize < $reconciliationBatchSize) {
    throw new InvalidArgumentException(
        'notifications.maintenance.max_batch_size doit être un entier strictement positif supérieur ou égal à notifications.reconciliation.batch_size.',
    );
}

$scheduleOverlapExpiresMinutes = filter_var(
    env('NOTIFICATIONS_SCHEDULE_OVERLAP_EXPIRES_MINUTES', 10),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]],
);

if ($scheduleOverlapExpiresMinutes === false) {
    throw new InvalidArgumentException(
        'notifications.operations.schedule_overlap_expires_minutes doit être un entier strictement positif.',
    );
}

return [

    /*
    |--------------------------------------------------------------------------
    | Domaines producteurs autorisés
    |--------------------------------------------------------------------------
    |
    | Liste blanche technique des domaines pouvant demander une distribution.
    | Les codes sont en minuscules et suivent la convention définie par
    | App\Shared\Notifications\Data\NotificationProducerData.
    |
    */

    'producers' => [
        'employees',
        'contracts',
        'social_rules',
        'planning',
        'sites',
        'time_tracking',
        'leave',
        'travel',
        'payroll_preparation',
        'documents',
    ],

    'retry' => [
        'max_attempts' => 8,
        'base_delay_seconds' => 60,
        'multiplier' => 2,
        'max_delay_seconds' => 3600,
        'jitter_ratio' => 0.25,
        'max_age_seconds' => 86400,
    ],

    'reconciliation' => [
        'stale_after_seconds' => 600,
        'batch_size' => $reconciliationBatchSize,
    ],

    'maintenance' => [
        'max_batch_size' => (int) $maxBatchSize,
    ],

    'dispatch' => [
        'reservation_seconds' => 900,
    ],

    'operations' => [
        'status_cache_store' => env('NOTIFICATIONS_OPERATIONS_CACHE_STORE'),
        'last_maintenance_cache_key' => 'notifications:maintenance:last_cycle',
        'schedule_lock_store' => env('NOTIFICATIONS_SCHEDULE_LOCK_STORE'),
        'schedule_on_one_server' => (bool) env('NOTIFICATIONS_SCHEDULE_ON_ONE_SERVER', false),
        'schedule_overlap_expires_minutes' => (int) $scheduleOverlapExpiresMinutes,
    ],

    'schedule' => [
        'enabled' => (bool) env('NOTIFICATIONS_SCHEDULE_ENABLED', true),
        'maintenance_cron' => env('NOTIFICATIONS_SCHEDULE_MAINTENANCE_CRON', '* * * * *'),
        'status_cron' => env('NOTIFICATIONS_SCHEDULE_STATUS_CRON', '*/15 * * * *'),
    ],

];
