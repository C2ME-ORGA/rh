<?php

namespace App\Shared\Authorization\Exceptions;

final class IncoherentSystemRoleException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Profil système incohérent.');
    }
}
