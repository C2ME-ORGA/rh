<?php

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
        'batch_size' => 100,
    ],

    'dispatch' => [
        'reservation_seconds' => 900,
    ],

    'operations' => [
        'status_cache_store' => env('NOTIFICATIONS_OPERATIONS_CACHE_STORE'),
        'last_maintenance_cache_key' => 'notifications:maintenance:last_cycle',
        'schedule_lock_store' => env('NOTIFICATIONS_SCHEDULE_LOCK_STORE'),
        'schedule_on_one_server' => (bool) env('NOTIFICATIONS_SCHEDULE_ON_ONE_SERVER', false),
        'schedule_overlap_expires_minutes' => (int) env('NOTIFICATIONS_SCHEDULE_OVERLAP_EXPIRES_MINUTES', 10),
    ],

    'schedule' => [
        'enabled' => (bool) env('NOTIFICATIONS_SCHEDULE_ENABLED', true),
        'maintenance_cron' => env('NOTIFICATIONS_SCHEDULE_MAINTENANCE_CRON', '* * * * *'),
        'status_cron' => env('NOTIFICATIONS_SCHEDULE_STATUS_CRON', '*/15 * * * *'),
    ],

];
