<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class EmployeePersonalPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 10;

    protected static function heading(): string
    {
        return 'Mes informations';
    }

    protected static function description(): string
    {
        return 'Cette zone accueillera les informations personnelles mises à votre disposition.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedUserCircle;
    }
}
