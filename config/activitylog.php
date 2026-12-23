<?php

use App\Shared\Audit\Actions\DisabledActivityLogCleanupAction;
use App\Shared\Audit\Actions\DisabledLogActivityAction;
use App\Shared\Audit\Models\AuditActivity;

return [

    /*
     * If set to false, no activities will be saved to the database.
     */
    'enabled' => env('ACTIVITYLOG_ENABLED', true),

    /*
     * Automatic cleanup is disabled for the Audit foundation: the retention
     * policy will be defined in a dedicated ticket. With null, the
     * activitylog:clean command rejects the default cleanup, and the clean_log
     * action below rejects any explicit --days invocation.
     */
    'clean_after_days' => null,

    /*
     * If no log name is passed to the activity() helper
     * we use this default log name.
     */
    'default_log_name' => 'audit',

    /*
     * You can specify an auth driver here that gets user models.
     * Unused by the Audit logger, which always sets the explicit actor.
     */
    'default_auth_driver' => null,

    /*
     * If set to true, the subject relationship on activities
     * will include soft deleted models.
     */
    'include_soft_deleted_subjects' => false,

    /*
     * Native Spatie model, minimally extended for Audit specific columns.
     */
    'activity_model' => AuditActivity::class,

    /*
     * These attributes will be excluded from logging for all models.
     */
    'default_except_attributes' => [],

    /*
     * Buffering is disabled so audit writes are synchronous and participate
     * in the caller business transaction.
     */
    'buffer' => [
        'enabled' => false,
    ],

    /*
     * These action classes can be overridden to customize how activities
     * are logged and cleaned. Your custom classes must extend the originals.
     */
    'actions' => [
        'log_activity' => DisabledLogActivityAction::class,
        'clean_log' => DisabledActivityLogCleanupAction::class,
    ],
];
