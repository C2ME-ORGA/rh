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

];
