<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;

final class AdminActionsPlaceholder extends DashboardPlaceholderWidget
{
    protected static ?int $sort = 20;

    protected static function heading(): string
    {
        return 'À traiter';
    }

    protected static function description(): string
    {
        return 'Cette zone sera dédiée aux actions et demandes nécessitant votre attention.';
    }

    protected static function icon(): Heroicon
    {
        return Heroicon::OutlinedClipboardDocumentCheck;
    }
}
