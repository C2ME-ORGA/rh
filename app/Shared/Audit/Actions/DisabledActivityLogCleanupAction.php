<?php

namespace App\Shared\Audit\Actions;

use LogicException;
use Spatie\Activitylog\Actions\CleanActivityLogAction;

final class DisabledActivityLogCleanupAction extends CleanActivityLogAction
{
    public function execute(int $maxAgeInDays, ?string $logName = null): int
    {
        throw new LogicException(
            'La purge des événements Audit est désactivée : aucune suppression automatique ou manuelle n’est autorisée.',
        );
    }
}
