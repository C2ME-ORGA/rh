<?php

namespace App\Domains\Employees\Filament\Resources\Employees\Pages;

use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Models\Employee;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewEmployee extends ViewRecord
{
    protected static string $resource = EmployeeResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            Action::make('bankDetails')
                ->label('Coordonnées bancaires')
                ->url(fn (Employee $record): string => EmployeeResource::getUrl('bank-details', ['record' => $record]))
                ->authorize('viewBankDetails'),
            EmployeeResource::deactivateAction(),
        ];
    }
}
