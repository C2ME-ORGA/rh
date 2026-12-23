<?php

namespace App\Shared\Authorization\Exceptions;

final class LastTechnicalAdminException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Le dernier administrateur technique ne peut pas être retiré ou remplacé.');
    }
}
