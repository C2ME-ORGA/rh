<?php

namespace App\Shared\Authorization\Services;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\PermissionCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

final class EloquentAuthorizationService implements AuthorizationService
{
    public function __construct(
        private readonly PermissionRegistry $registry,
    ) {}

    public function hasPermission(User $user, string $permission): bool
    {
        if (
            ! $user->exists
            || ! PermissionCode::isValid($permission)
            || $this->registry->find($permission) === null
        ) {
            return false;
        }

        $model = Permission::query()
            ->where('code', $permission)
            ->whereHas('roles.users', function (Builder $query) use ($user): void {
                $query->where('users.id', $user->getKey());
            })
            ->first();

        return $model instanceof Permission && hash_equals($model->code, $permission);
    }

    public function authorize(User $user, string $permission): void
    {
        if (! $this->hasPermission($user, $permission)) {
            throw new AuthorizationException;
        }
    }

    public function hasRole(User $user, string $roleCode): bool
    {
        if (! $user->exists || $roleCode === '') {
            return false;
        }

        $role = Role::query()
            ->whereHas('users', function (Builder $query) use ($user): void {
                $query->where('users.id', $user->getKey());
            })
            ->first();

        return $role instanceof Role && hash_equals($role->code, $roleCode);
    }
}
