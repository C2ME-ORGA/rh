<?php

namespace App\Shared\Authorization\Filament\Resources\Permissions\Pages;

use App\Shared\Authorization\Filament\Resources\Permissions\PermissionResource;
use Filament\Resources\Pages\ViewRecord;

class ViewPermission extends ViewRecord
{
    protected static string $resource = PermissionResource::class;
}
