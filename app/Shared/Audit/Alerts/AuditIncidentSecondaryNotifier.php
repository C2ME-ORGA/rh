<?php

namespace App\Shared\Audit\Alerts;

use App\Shared\Audit\Data\AuditIncident;

interface AuditIncidentSecondaryNotifier
{
    /**
     * Retourne true si la notification complémentaire a été émise, false si
     * le canal n'est pas applicable (aucun technical_admin authentifié).
     */
    public function notify(AuditIncident $incident): bool;
}
