<?php

namespace App\Shared\Authorization\Policies;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Support\AuthorizationPermissions;

final class UserPolicy
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->authorization->hasPermission($user, AuthorizationPermissions::ASSIGNMENTS_MANAGE);
    }

    public function view(User $user, User $target): bool
    {
        return $this->authorization->hasPermission($user, AuthorizationPermissions::ASSIGNMENTS_MANAGE);
    }

    public function assignRole(User $user, User $target): bool
    {
        return $this->canManageTarget($user, $target)
            && $target->role_id === null;
    }

    public function changeRole(User $user, User $target): bool
    {
        return $this->canManageTarget($user, $target)
            && $target->role_id !== null;
    }

    public function removeRole(User $user, User $target): bool
    {
        return $this->canManageTarget($user, $target)
            && $target->role_id !== null;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, User $target): bool
    {
        return false;
    }

    public function delete(User $user, User $target): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function canManageTarget(User $user, User $target): bool
    {
        return $this->authorization->hasPermission($user, AuthorizationPermissions::ASSIGNMENTS_MANAGE)
            && (int) $user->getKey() !== (int) $target->getKey();
    }
}
