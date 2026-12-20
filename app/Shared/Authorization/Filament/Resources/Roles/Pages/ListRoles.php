<?php

namespace App\Shared\Authorization\Filament\Resources\Roles\Pages;

use App\Shared\Authorization\Filament\Resources\Roles\RoleResource;
use Filament\Resources\Pages\ListRecords;

class ListRoles extends ListRecords
{
    protected static string $resource = RoleResource::class;
}
