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
        return 'Cette zone présentera vos démarches et demandes en cours.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedClipboardDocumentList;
    }

    /**
     * @return list<string>
     */
    protected static function unavailableFeatures(): array
    {
        return [
            'Contrats',
            'Congés et absences',
            'Planning',
            'Pointages',
            'Déplacements',
        ];
    }
}
