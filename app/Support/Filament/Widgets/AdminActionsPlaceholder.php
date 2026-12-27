<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class AdminActionsPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 50;

    protected static function heading(): string
    {
        return 'À traiter';
    }

    protected static function description(): string
    {
        return 'Cette zone regroupera les actions et demandes nécessitant votre attention.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedClipboardDocumentCheck;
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
            'Documents',
            'Préparation de paie',
        ];
    }
}
