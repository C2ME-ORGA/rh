<?php

namespace App\Shared\Authorization\Services;

use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\IncoherentSystemRoleException;
use App\Shared\Authorization\Exceptions\RoleNotFoundException;
use App\Shared\Authorization\Models\Role;

final class SystemRoleLock
{
    public function lock(SystemRole $systemRole): Role
    {
        $role = Role::query()
            ->where('code', $systemRole->value)
            ->lockForUpdate()
            ->first();

        if (! $role instanceof Role) {
            throw new RoleNotFoundException;
        }

        if (! $role->is_system || ! hash_equals($role->code, $systemRole->value)) {
            throw new IncoherentSystemRoleException;
        }

        return $role;
    }
}
