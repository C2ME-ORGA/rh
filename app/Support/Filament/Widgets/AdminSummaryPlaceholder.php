<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class AdminSummaryPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 10;

    protected static function heading(): string
    {
        return 'Synthèse générale';
    }

    protected static function description(): string
    {
        return 'Cet espace accueillera les indicateurs clés de l’activité administrative.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedSquares2x2;
    }
}
