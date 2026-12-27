<?php

namespace App\Shared\Audit\Filament;

use App\Models\User;
use App\Shared\Audit\Alerts\AuditIncidentSecondaryNotifier;
use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditIncidentSeverity;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

final class AuditFilamentIncidentNotifier implements AuditIncidentSecondaryNotifier
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function notify(AuditIncident $incident): bool
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        if (! $this->authorization->hasRole($user, SystemRole::TechnicalAdmin->value)) {
            return false;
        }

        $notification = Notification::make()
            ->title($this->title($incident))
            ->body($this->body($incident));

        if ($incident->severity === AuditIncidentSeverity::Critical) {
            $notification->danger();
        } else {
            $notification->warning();
        }

        $notification->send();

        return true;
    }

    private function title(AuditIncident $incident): string
    {
        return sprintf(
            'Alerte Audit %s — %s',
            $incident->severity->label(),
            $incident->nature,
        );
    }

    private function body(AuditIncident $incident): string
    {
        $lines = [
            'Code : '.$incident->code->value,
            'Action : '.($incident->action ?? 'Non applicable'),
            'Environnement : '.$incident->environment,
            'État : '.$incident->state->label(),
            'Résumé : '.$incident->summary,
        ];

        if ($incident->correlationId !== null) {
            $lines[] = 'Correlation ID : '.$incident->correlationId;
        }

        return implode("\n", $lines);
    }
}
