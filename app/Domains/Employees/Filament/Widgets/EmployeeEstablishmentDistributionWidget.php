<?php

namespace App\Domains\Employees\Filament\Widgets;

use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeWorkforceReader;
use App\Models\User;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class EmployeeEstablishmentDistributionWidget extends Widget
{
    protected string $view = 'filament.widgets.employee-establishment-distribution';

    protected static ?int $sort = 20;

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && Gate::forUser($user)->allows('viewAny', Employee::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return ['state' => 'forbidden', 'distribution' => []];
        }

        try {
            $distribution = app(EmployeeWorkforceReader::class)->distributionByEstablishment($user);
        } catch (AuthorizationException) {
            return ['state' => 'forbidden', 'distribution' => []];
        } catch (Throwable $exception) {
            report($exception);

            return ['state' => 'error', 'distribution' => []];
        }

        return [
            'state' => $distribution === [] ? 'empty' : 'ready',
            'distribution' => $distribution,
        ];
    }
}
