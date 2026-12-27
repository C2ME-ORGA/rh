<?php

namespace App\Shared\Audit\Filament\Widgets;

use App\Models\User;
use App\Shared\Audit\Data\AuditEventSummary;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Services\AuditEventReader;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Throwable;

final class AuditRecentActivityWidget extends Widget
{
    protected string $view = 'filament.widgets.audit-recent-activity';

    protected static ?int $sort = 30;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && Gate::forUser($user)->allows('viewAny', AuditActivity::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return $this->viewData('forbidden');
        }

        try {
            if (! Gate::forUser($user)->allows('viewAny', AuditActivity::class)) {
                return $this->viewData('forbidden');
            }

            $result = app(AuditEventReader::class)->search(limit: 5);
        } catch (Throwable $exception) {
            report($exception);

            return $this->viewData('error');
        }

        $events = array_map(
            fn (AuditEventSummary $event): array => [
                'occurredAt' => $event->occurredAt?->format('d/m/Y H:i') ?? 'Non renseignée',
                'action' => $event->action !== '' ? $event->action : 'Action non renseignée',
                'actorTypeLabel' => $this->actorTypeLabel($event->actorType),
                'outcomeLabel' => $this->outcomeLabel($event->outcome),
                'outcomeColor' => $this->outcomeColor($event->outcome),
            ],
            $result['items'],
        );

        return $this->viewData($events === [] ? 'empty' : 'ready', [
            'events' => $events,
            'auditUrl' => Route::has('filament.admin.resources.audit-events.index')
                ? route('filament.admin.resources.audit-events.index')
                : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function viewData(string $state, array $data = []): array
    {
        return [
            'state' => $state,
            'events' => [],
            'auditUrl' => null,
            ...$data,
        ];
    }

    private function actorTypeLabel(?string $actorType): string
    {
        return match ($actorType) {
            'user' => 'Utilisateur',
            'system' => 'Système',
            'anonymous' => 'Anonyme',
            default => 'Non renseigné',
        };
    }

    private function outcomeLabel(?string $outcome): string
    {
        return match ($outcome) {
            'success' => 'Succès',
            'failure' => 'Échec',
            default => 'Non renseigné',
        };
    }

    private function outcomeColor(?string $outcome): string
    {
        return match ($outcome) {
            'success' => 'success',
            'failure' => 'danger',
            default => 'gray',
        };
    }
}
