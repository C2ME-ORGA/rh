<?php

namespace App\Shared\Authorization\Exceptions;

final class RoleNotFoundException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Profil système introuvable.');
    }
}
