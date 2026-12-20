<?php

namespace App\Shared\Authorization\Exceptions;

final class TargetUserNotFoundException extends AuthorizationMutationException
{
    public function __construct()
    {
        parent::__construct('Utilisateur cible introuvable.');
    }
}
