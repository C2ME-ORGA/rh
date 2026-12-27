<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class AdminActivityPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 30;

    protected static function heading(): string
    {
        return 'Activité récente';
    }

    protected static function description(): string
    {
        return 'Cet emplacement présentera les derniers événements et mouvements de l’administration.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedClock;
    }
}
