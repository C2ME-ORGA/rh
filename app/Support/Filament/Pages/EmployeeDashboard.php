<?php

namespace App\Support\Filament\Pages;

use Filament\Pages\Dashboard;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\WidgetConfiguration;

class EmployeeDashboard extends Dashboard
{
    protected static ?string $title = 'Mon espace salarié';

    protected static ?string $slug = 'dashboard';

    public function getSubheading(): string
    {
        return 'Bienvenue dans votre espace personnel.';
    }

    /**
     * @return array<string, int>
     */
    public function getColumns(): array
    {
        return [
            'default' => 1,
            'md' => 2,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.pages.employee-dashboard-hero'),
                Grid::make(1)->schema(fn (): array => $this->getWidgetsSchemaComponents([
                    AccountWidget::class,
                ])),
                Grid::make($this->getColumns())->schema(fn (): array => $this->getWidgetsSchemaComponents(
                    $this->widgetsExcept([
                        AccountWidget::class,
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
