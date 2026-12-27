<?php

namespace App\Shared\Audit\Filament\Widgets;

use App\Models\User;
use App\Shared\Audit\Data\AuditDiagnosticCheck;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Services\AuditDiagnosticsService;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class AuditAvailabilityWidget extends Widget
{
    protected string $view = 'filament.widgets.audit-availability';

    protected static ?int $sort = 40;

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

            $diagnostics = app(AuditDiagnosticsService::class);
            $checks = $diagnostics->inspect();
            $overallStatus = $diagnostics->overallStatus($checks);
        } catch (Throwable $exception) {
            report($exception);

            return $this->viewData('error');
        }

        if ($checks === []) {
            return $this->viewData('empty');
        }

        $formattedChecks = array_map(
            fn (AuditDiagnosticCheck $check): array => [
                'label' => $check->label,
                'statusLabel' => $check->statusLabel(),
                'color' => match ($check->ok) {
                    true => 'success',
                    false => 'danger',
                    null => 'gray',
                },
            ],
            $checks,
        );

        return $this->viewData('ready', [
            'overallLabel' => match ($overallStatus) {
                'opérationnel' => 'Opérationnel',
                'dégradé' => 'Dégradé',
                default => 'Indisponible',
            },
            'overallColor' => match ($overallStatus) {
                'opérationnel' => 'success',
                'dégradé' => 'warning',
                default => 'danger',
            },
            'checks' => $formattedChecks,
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
            'overallLabel' => null,
            'overallColor' => 'gray',
            'checks' => [],
            ...$data,
        ];
    }
}
