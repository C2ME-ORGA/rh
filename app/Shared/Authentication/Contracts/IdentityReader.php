<?php

namespace App\Shared\Authentication\Contracts;

use App\Shared\Authentication\Data\IdentityData;
use InvalidArgumentException;

/**
 * Contrat public de lecture d'une identité technique d'utilisateur.
 *
 * Cette lecture vérifie uniquement la présence de l'identité auprès du
 * fournisseur d'utilisateurs Laravel configuré. Elle ne représente ni un
 * compte actif, ni un accès autorisé ou révoqué, ni une authentification
 * réussie, ni une décision d'autorisation.
 */
interface IdentityReader
{
    /**
     * Retourne l'identité technique minimale pour l'identifiant fourni, ou
     * null lorsque l'identité n'est pas connue du fournisseur configuré.
     *
     * @throws InvalidArgumentException lorsque l'identifiant n'est pas un entier positif
     */
    public function forUserId(int $userId): ?IdentityData;
}
