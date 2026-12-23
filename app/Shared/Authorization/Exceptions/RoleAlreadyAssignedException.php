<?php

namespace App\Shared\Authorization\Exceptions;

final class RoleAlreadyAssignedException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Cet utilisateur possède déjà un profil attribué.');
    }
}
