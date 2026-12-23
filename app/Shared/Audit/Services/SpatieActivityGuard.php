<?php

namespace App\Shared\Audit\Services;

use LogicException;
use Spatie\Activitylog\Models\Activity;

/**
 * Bloque toute écriture directe via le modèle Spatie natif. Le modèle Audit
 * étend Activity mais déclenche ses propres événements Eloquent sous sa
 * propre classe ; il n'est donc pas affecté par ces gardes.
 */
final class SpatieActivityGuard
{
    public function register(): void
    {
        $deny = static function (Activity $activity): never {
            throw new LogicException(
                'Le modèle Spatie Activitylog est bloqué en écriture : utilisez App\\Shared\\Audit\\Contracts\\AuditLogger.',
            );
        };

        Activity::saving($deny);
        Activity::creating($deny);
        Activity::updating($deny);
        Activity::deleting($deny);
    }
}
