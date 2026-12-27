<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class EmployeeRequestsPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 20;

    protected static function heading(): string
    {
        return 'Mes démarches';
    }

    protected static function description(): string
    {
        return 'Cet espace présentera vos démarches et demandes en cours.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedClipboardDocumentList;
    }
}
