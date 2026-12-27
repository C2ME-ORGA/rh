<?php

namespace App\Providers\Filament;

use App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile;
use App\Domains\Employees\Filament\Widgets\EmployeeSelfSummaryWidget;
use App\Support\Filament\Pages\EmployeeDashboard;
use App\Support\Filament\PanelAccess;
use App\Support\Filament\PanelDefaults;
use App\Support\Filament\Widgets\EmployeeActivityPlaceholder;
use App\Support\Filament\Widgets\EmployeeDocumentsPlaceholder;
use App\Support\Filament\Widgets\EmployeeRequestsPlaceholder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;

class EmployeePanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return PanelDefaults::configure(
            $panel
                ->id(PanelAccess::EMPLOYEE)
                ->path(PanelAccess::EMPLOYEE)
                ->brandName('RH C2ME — Espace salarié'),
        )
            ->pages([
                EmployeeDashboard::class,
                EmployeeProfile::class,
            ])
            ->widgets([
                AccountWidget::class,
                EmployeeSelfSummaryWidget::class,
                EmployeeRequestsPlaceholder::class,
                EmployeeDocumentsPlaceholder::class,
                EmployeeActivityPlaceholder::class,
            ]);
    }
}
