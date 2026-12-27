<?php

return [

    'alerts' => [

        'dedup_store' => env('AUDIT_ALERT_DEDUP_STORE', 'redis'),

        'reminder_seconds' => (int) env('AUDIT_ALERT_REMINDER_SECONDS', 900),

        'mailer' => env('AUDIT_ALERT_MAILER', 'smtp'),

        'fallback_recipients' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AUDIT_ALERT_FALLBACK_RECIPIENTS', '')),
        ))),

    ],

    'backup' => [

        'bucket' => env('AUDIT_BACKUP_BUCKET') ?: 'c2me-rh-backups',

        'region' => env('AUDIT_BACKUP_REGION') ?: 'gra',

        'endpoint' => env('AUDIT_BACKUP_ENDPOINT') ?: 'https://s3.gra.io.cloud.ovh.net',

        'use_path_style_endpoint' => (bool) env('AUDIT_BACKUP_USE_PATH_STYLE_ENDPOINT', false),

        'access_key' => env('AUDIT_BACKUP_ACCESS_KEY_ID') ?: env('AWS_ACCESS_KEY_ID'),

        'secret_key' => env('AUDIT_BACKUP_SECRET_ACCESS_KEY') ?: env('AWS_SECRET_ACCESS_KEY'),

        'working_dir' => env('AUDIT_BACKUP_WORKING_DIR') ?: storage_path('app/private/backup-work'),

        'min_free_bytes' => (int) env('AUDIT_BACKUP_MIN_FREE_BYTES', 268435456),

        'frame_size' => (int) env('AUDIT_BACKUP_FRAME_SIZE', 67108864),

        'max_plaintext_bytes' => (int) env('AUDIT_BACKUP_MAX_PLAINTEXT_BYTES', 1099511627776),

        'include_paths' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AUDIT_BACKUP_PATHS', '')),
        ))),

        'master_key_id' => env('AUDIT_BACKUP_KEY_ID') ?: 'v1',

        'master_key' => env('AUDIT_BACKUP_MASTER_KEY'),

        'master_keys' => env('AUDIT_BACKUP_MASTER_KEYS'),

        'signing_key_id' => env('AUDIT_BACKUP_SIGNING_KEY_ID') ?: 'v1',

        'signing_private_key' => env('AUDIT_BACKUP_SIGNING_PRIVATE_KEY'),

        'signing_private_keys' => env('AUDIT_BACKUP_SIGNING_PRIVATE_KEYS'),

        'signing_public_key' => env('AUDIT_BACKUP_SIGNING_PUBLIC_KEY'),

        'signing_public_keys' => env('AUDIT_BACKUP_SIGNING_PUBLIC_KEYS'),

        'worker_pause_commands' => env('AUDIT_BACKUP_WORKER_PAUSE_COMMANDS'),

        'worker_stop_check_commands' => env('AUDIT_BACKUP_WORKER_STOP_CHECK_COMMANDS'),

        'worker_resume_commands' => env('AUDIT_BACKUP_WORKER_RESUME_COMMANDS'),

        'worker_resume_check_commands' => env('AUDIT_BACKUP_WORKER_RESUME_CHECK_COMMANDS'),

        'dump_binary' => env('AUDIT_BACKUP_DUMP_BINARY'),

        'restore_binary' => env('AUDIT_BACKUP_RESTORE_BINARY'),

        'restore_connection' => env('AUDIT_RESTORE_DB_CONNECTION') ?: 'audit_restore',

        'restore_files_dir' => env('AUDIT_RESTORE_FILES_DIR') ?: storage_path('app/private/restore'),

    ],

];
