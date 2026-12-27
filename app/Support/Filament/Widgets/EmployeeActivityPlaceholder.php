<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class EmployeeActivityPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 40;

    protected static function heading(): string
    {
        return 'Mon activité';
    }

    protected static function description(): string
    {
        return 'Cette zone présentera les dernières informations liées à votre espace personnel.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedClock;
    }

    /**
     * @return list<string>
     */
    protected static function unavailableFeatures(): array
    {
        return [
            'Activité personnelle salarié',
        ];
    }
}
