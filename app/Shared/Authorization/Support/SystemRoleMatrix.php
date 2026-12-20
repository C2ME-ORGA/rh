<?php

namespace App\Shared\Authorization\Support;

use App\Shared\Authorization\Enums\SystemRole;
use LogicException;

final class SystemRoleMatrix
{
    /**
     * @return array<string, list<string>>
     */
    public static function all(): array
    {
        return [
            SystemRole::TechnicalAdmin->value => [
                AuthorizationPermissions::ROLES_VIEW,
                AuthorizationPermissions::ROLES_MANAGE,
                AuthorizationPermissions::PERMISSIONS_VIEW,
                AuthorizationPermissions::PERMISSIONS_MANAGE,
                AuthorizationPermissions::ASSIGNMENTS_MANAGE,
            ],
            SystemRole::Management->value => [
                'employees.view',
                'employees.create',
                'employees.update',
                'employees.deactivate',
                'employees.bank-details.view',
                'employees.bank-details.update',
            ],
            SystemRole::Employee->value => [
                'employees.self.view',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function for(SystemRole $role): array
    {
        $matrix = self::all();

        if (! array_key_exists($role->value, $matrix)) {
            throw new LogicException("Aucune matrice n’est définie pour le profil {$role->value}.");
        }

        return $matrix[$role->value];
    }
}
