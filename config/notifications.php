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

];
