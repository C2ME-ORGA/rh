<?php

namespace App\Domains\Employees\Filament\Widgets;

use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeSelfProfileReader;
use App\Models\User;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class EmployeeSelfSummaryWidget extends Widget
{
    /**
     * Le widget est placé dans le répertoire de découverte Administration
     * mais ne doit être enregistré que explicitement dans le panel Salarié.
     */
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.employee-self-summary';

    protected static ?int $sort = 10;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && Gate::forUser($user)->allows('viewOwnProfile', Employee::class);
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
            $summary = app(EmployeeSelfProfileReader::class)->summaryForUser($user);
        } catch (AuthorizationException) {
            return $this->viewData('forbidden');
        } catch (Throwable $exception) {
            report($exception);

            return $this->viewData('error');
        }

        if ($summary === null) {
            return $this->viewData('empty');
        }

        return $this->viewData('ready', [
            'employeeNumber' => $summary->employeeNumber,
            'statusLabel' => $summary->status->label(),
            'statusColor' => $summary->status === EmployeeStatus::Active ? 'success' : 'gray',
            'establishmentLabel' => $summary->establishmentName ?? 'Non renseigné',
            'entryDateLabel' => $summary->companyEntryDate->format('d/m/Y'),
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
            'employeeNumber' => null,
            'statusLabel' => null,
            'statusColor' => 'gray',
            'establishmentLabel' => null,
            'entryDateLabel' => null,
            'profileUrl' => route('filament.employee.pages.mon-dossier'),
            ...$data,
        ];
    }
}
