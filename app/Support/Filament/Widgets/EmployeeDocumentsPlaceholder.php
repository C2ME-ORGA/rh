<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class EmployeeDocumentsPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 30;

    protected static function heading(): string
    {
        return 'Mes documents';
    }

    protected static function description(): string
    {
        return 'Cette zone regroupera les documents auxquels vous avez accès.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedFolderOpen;
    }

    /**
     * @return list<string>
     */
    protected static function unavailableFeatures(): array
    {
        return [
            'Documents',
        ];
    }
}
