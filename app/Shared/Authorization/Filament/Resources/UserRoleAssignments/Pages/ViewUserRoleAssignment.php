<?php

namespace App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages;

use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\UserRoleAssignmentResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewUserRoleAssignment extends ViewRecord
{
    protected static string $resource = UserRoleAssignmentResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            UserRoleAssignmentResource::assignAction(),
            UserRoleAssignmentResource::changeAction(),
            UserRoleAssignmentResource::removeAction(),
        ];
    }
}
