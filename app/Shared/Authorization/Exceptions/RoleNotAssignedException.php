<?php

namespace App\Shared\Authorization\Exceptions;

final class RoleNotAssignedException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Cet utilisateur ne possède aucun profil attribué.');
    }
}
