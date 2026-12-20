<?php

namespace App\Domains\Employees\Filament\Resources\Employees\Pages;

use App\Domains\Employees\Actions\UpdateEmployee as UpdateEmployeeAction;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Models\Employee;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class EditEmployee extends EditRecord
{
    protected static string $resource = EmployeeResource::class;

    protected function authorizeAccess(): void
    {
        $record = $this->getRecord();

        EmployeeResource::authorizeView($record);
        EmployeeResource::authorizeEdit($record);
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            EmployeeResource::deactivateAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User && $record instanceof Employee, 403);

        return app(UpdateEmployeeAction::class)->execute($record, $data, $actor);
    }
}
