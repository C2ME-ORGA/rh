<?php

namespace App\Shared\Authorization\Policies;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\AuthorizationPermissions;

final class RolePolicy
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->authorization->hasPermission($user, AuthorizationPermissions::ROLES_VIEW);
    }

    public function view(User $user, Role $role): bool
    {
        return $this->authorization->hasPermission($user, AuthorizationPermissions::ROLES_VIEW);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Role $role): bool
    {
        return false;
    }

    public function delete(User $user, Role $role): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
