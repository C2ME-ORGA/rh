<?php

namespace App\Shared\Audit\Support;

use App\Shared\Audit\Actions\DisabledActivityLogCleanupAction;
use App\Shared\Audit\Actions\DisabledLogActivityAction;
use App\Shared\Audit\Exceptions\AuditConfigurationException;
use App\Shared\Audit\Models\AuditActivity;

/**
 * Refuse les configurations Spatie incompatibles avec les garanties Audit.
 */
final class AuditConfigurationGuard
{
    public function assertSafe(): void
    {
        if (config('activitylog.activity_model') !== AuditActivity::class) {
            throw new AuditConfigurationException(
                'Configuration Audit dangereuse : activitylog.activity_model doit être '.AuditActivity::class.'.',
            );
        }

        if (config('activitylog.buffer.enabled', false) !== false) {
            throw new AuditConfigurationException(
                'Configuration Audit dangereuse : le buffer Activitylog doit rester désactivé pour des écritures synchrones et transactionnelles.',
            );
        }

        if (config('activitylog.actions.log_activity') !== DisabledLogActivityAction::class) {
            throw new AuditConfigurationException(
                'Configuration Audit dangereuse : l’action log_activity de Spatie doit être désactivée.',
            );
        }

        if (config('activitylog.actions.clean_log') !== DisabledActivityLogCleanupAction::class) {
            throw new AuditConfigurationException(
                'Configuration Audit dangereuse : l’action clean_log de Spatie doit être désactivée.',
            );
        }
    }
}
