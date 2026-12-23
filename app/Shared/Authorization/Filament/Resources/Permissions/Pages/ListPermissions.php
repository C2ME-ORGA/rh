<?php

namespace App\Shared\Authorization\Filament\Resources\Permissions\Pages;

use App\Shared\Authorization\Filament\Resources\Permissions\PermissionResource;
use Filament\Resources\Pages\ListRecords;

class ListPermissions extends ListRecords
{
    protected static string $resource = PermissionResource::class;
}
