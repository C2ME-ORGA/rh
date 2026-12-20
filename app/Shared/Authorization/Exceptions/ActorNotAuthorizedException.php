<?php

namespace App\Shared\Authorization\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

final class ActorNotAuthorizedException extends AuthorizationException
{
    public function __construct()
    {
        parent::__construct('Acteur non autorisé à gérer les habilitations.');
    }
}
