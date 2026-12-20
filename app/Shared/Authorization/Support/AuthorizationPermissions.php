<?php

namespace App\Shared\Authorization\Support;

use App\Shared\Authorization\Data\PermissionDefinition;

final class AuthorizationPermissions
{
    public const string ROLES_VIEW = 'authorization.roles.view';

    public const string ROLES_MANAGE = 'authorization.roles.manage';

    public const string PERMISSIONS_VIEW = 'authorization.permissions.view';

    public const string PERMISSIONS_MANAGE = 'authorization.permissions.manage';

    public const string ASSIGNMENTS_MANAGE = 'authorization.assignments.manage';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(
                code: self::ROLES_VIEW,
                name: 'Consulter les profils',
                domain: 'authorization',
                description: 'Consulter les profils et leurs permissions.',
                isSensitive: true,
            ),
            new PermissionDefinition(
                code: self::ROLES_MANAGE,
                name: 'Gérer les profils',
                domain: 'authorization',
                description: 'Créer, modifier et supprimer les profils non système.',
                isSensitive: true,
            ),
            new PermissionDefinition(
                code: self::PERMISSIONS_VIEW,
                name: 'Consulter les permissions',
                domain: 'authorization',
                description: 'Consulter le catalogue des permissions.',
                isSensitive: true,
            ),
            new PermissionDefinition(
                code: self::PERMISSIONS_MANAGE,
                name: 'Gérer les permissions',
                domain: 'authorization',
                description: 'Gérer les permissions et leur attribution aux profils.',
                isSensitive: true,
            ),
            new PermissionDefinition(
                code: self::ASSIGNMENTS_MANAGE,
                name: 'Gérer les attributions de profils',
                domain: 'authorization',
                description: 'Attribuer ou retirer le profil d’un utilisateur.',
                isSensitive: true,
            ),
        ];
    }
}
