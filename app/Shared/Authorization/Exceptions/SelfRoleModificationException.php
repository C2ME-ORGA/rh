<?php

namespace App\Shared\Authorization\Exceptions;

final class SelfRoleModificationException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Un utilisateur ne peut pas modifier son propre profil.');
    }
}
