<?php

namespace App\Providers\Filament;

use App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile;
use App\Support\Filament\PanelAccess;
use App\Support\Filament\PanelDefaults;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;

class EmployeePanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return PanelDefaults::configure(
            $panel
                ->id(PanelAccess::EMPLOYEE)
                ->path(PanelAccess::EMPLOYEE)
                ->brandName('RH C2ME — Espace salarié')
                ->colors([
                    'primary' => Color::Emerald,
                ]),
        )
            ->pages([
                Dashboard::class,
                EmployeeProfile::class,
            ])
            ->widgets([
                AccountWidget::class,
            ]);
    }
}
