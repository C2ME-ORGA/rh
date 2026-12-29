<?php

namespace App\Shared\Authentication\Contracts;

use App\Shared\Authentication\Data\AccessStateData;
use InvalidArgumentException;

/**
 * Contrat public de lecture de l'état technique d'accès d'un utilisateur.
 *
 * Cette lecture ne réalise aucune décision d'autorisation et ne consulte
 * aucune règle métier de cycle de vie des comptes. Elle retourne null lorsque
 * l'identité n'est pas connue du fournisseur d'utilisateurs Laravel configuré.
 */
interface AccessStateReader
{
    /**
     * Retourne l'état technique connu pour l'identifiant utilisateur fourni.
     *
     * @throws InvalidArgumentException lorsque l'identifiant n'est pas un entier positif
     */
    public function forUserId(int $userId): ?AccessStateData;
}
