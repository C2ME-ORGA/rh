<?php

namespace App\Shared\Authorization\Exceptions;

final class TechnicalAdminAlreadyExistsException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Un administrateur technique existe déjà.');
    }
}
