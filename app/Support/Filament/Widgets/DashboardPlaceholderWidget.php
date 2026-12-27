<?php

namespace App\Support\Filament\Widgets;

use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;

abstract class DashboardPlaceholderWidget extends Widget
{
    protected string $view = 'filament.widgets.dashboard-placeholder';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 1;

    abstract protected static function heading(): string;

    abstract protected static function description(): string;

    abstract protected static function icon(): Heroicon;

    /**
     * @return list<string>
     */
    protected static function unavailableFeatures(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'heading' => static::heading(),
            'description' => static::description(),
            'icon' => static::icon(),
            'features' => static::unavailableFeatures(),
        ];
    }
}
