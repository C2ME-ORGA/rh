<?php

namespace App\Shared\Authorization\Services;

use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\SystemRoleMatrix;
use Illuminate\Support\Facades\DB;
use LogicException;

final class RolePermissionSynchronizer
{
    public function __construct(
        private readonly PermissionRegistry $registry,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public function sync(): array
    {
        return DB::transaction(function (): array {
            $matrix = SystemRoleMatrix::all();
            $knownRoleCodes = array_map(
                fn (SystemRole $systemRole): string => $systemRole->value,
                SystemRole::cases(),
            );

            foreach (array_keys($matrix) as $matrixRoleCode) {
                if (! in_array($matrixRoleCode, $knownRoleCodes, true)) {
                    throw new LogicException("Profil système inconnu dans la matrice : {$matrixRoleCode}.");
                }
            }

            $assignments = [];

            foreach (SystemRole::cases() as $systemRole) {
                $role = Role::query()
                    ->where('code', $systemRole->value)
                    ->lockForUpdate()
                    ->first();

                if (! $role instanceof Role || ! $role->is_system || ! hash_equals($role->code, $systemRole->value)) {
                    throw new LogicException("Le profil système {$systemRole->value} est absent ou incohérent.");
                }

                $permissionCodes = $matrix[$systemRole->value] ?? [];

                if (count($permissionCodes) !== count(array_unique($permissionCodes))) {
                    throw new LogicException("La matrice du profil {$systemRole->value} contient des doublons.");
                }

                $permissionIds = [];

                foreach ($permissionCodes as $permissionCode) {
                    if ($this->registry->find($permissionCode) === null) {
                        throw new LogicException(
                            "La permission {$permissionCode} n’est pas déclarée dans le registre.",
                        );
                    }

                    $permission = Permission::query()
                        ->where('code', $permissionCode)
                        ->first();

                    if (! $permission instanceof Permission || ! hash_equals($permission->code, $permissionCode)) {
                        throw new LogicException(
                            "La permission déclarée {$permissionCode} est absente de la base.",
                        );
                    }

                    $permissionIds[] = $permission->getKey();
                }

                $role->permissions()->sync($permissionIds);
                $assignments[$systemRole->value] = $permissionCodes;
            }

            return $assignments;
        });
    }
}
