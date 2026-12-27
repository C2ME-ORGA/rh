<?php

namespace App\Domains\Employees\Filament\Resources\Employees\Pages;

use App\Domains\Employees\Actions\CreateEmployee as CreateEmployeeAction;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateEmployee extends CreateRecord
{
    protected static string $resource = EmployeeResource::class;

    protected static ?string $title = 'Créer un salarié';

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = Auth::user();

        abort_unless($actor instanceof User, 403);

        return app(CreateEmployeeAction::class)->execute($data, $actor);
    }
}
