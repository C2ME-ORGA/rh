<?php

namespace App\Support\Filament\Pages;

use Filament\Pages\Dashboard;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Filament\Widgets\WidgetConfiguration;

class AdminDashboard extends Dashboard
{
    protected static ?string $title = 'Tableau de bord';

    protected static ?string $slug = 'dashboard';

    public function getSubheading(): string
    {
        return 'Vue d’ensemble de l’espace Administration';
    }

    /**
     * @return array<string, int>
     */
    public function getColumns(): array
    {
        return [
            'default' => 1,
            'md' => 2,
            'xl' => 3,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.pages.admin-dashboard-hero'),
                Grid::make([
                    'default' => 1,
                    'md' => 2,
                ])->schema(fn (): array => $this->getWidgetsSchemaComponents([
                    AccountWidget::class,
                    FilamentInfoWidget::class,
                ])),
                Grid::make($this->getColumns())->schema(fn (): array => $this->getWidgetsSchemaComponents(
                    $this->widgetsExcept([
                        AccountWidget::class,
                        FilamentInfoWidget::class,
                    ]),
                )),
            ]);
    }

    /**
     * @param  list<class-string>  $excludedWidgets
     * @return array<int, string|WidgetConfiguration>
     */
    private function widgetsExcept(array $excludedWidgets): array
    {
        return array_values(array_filter(
            $this->getWidgets(),
            function (string|WidgetConfiguration $widget) use ($excludedWidgets): bool {
                $widgetClass = $widget instanceof WidgetConfiguration ? $widget->widget : $widget;

                return ! in_array($widgetClass, $excludedWidgets, true);
            },
        ));
    }
}
