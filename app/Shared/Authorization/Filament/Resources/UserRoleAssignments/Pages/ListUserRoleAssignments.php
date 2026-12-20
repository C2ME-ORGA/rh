<?php

namespace App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages;

use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\UserRoleAssignmentResource;
use Filament\Resources\Pages\ListRecords;

class ListUserRoleAssignments extends ListRecords
{
    protected static string $resource = UserRoleAssignmentResource::class;
}
