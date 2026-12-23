<?php

namespace App\Shared\Audit\Actions;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\Activitylog\Actions\LogActivityAction;

/**
 * Désactive totalement le logger natif de Spatie : seule l'interface publique
 * AuditLogger peut créer un événement Audit.
 */
final class DisabledLogActivityAction extends LogActivityAction
{
    public function execute(Model $activity, string $description): Model
    {
        throw new LogicException(
            'La journalisation Spatie Activitylog est désactivée : utilisez App\\Shared\\Audit\\Contracts\\AuditLogger.',
        );
    }
}
