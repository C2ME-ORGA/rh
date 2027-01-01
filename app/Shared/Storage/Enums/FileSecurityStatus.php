<?php

namespace App\Shared\Storage\Enums;

/**
 * État public du contrôle de sécurité d'une version documentaire.
 *
 * Aucun statut effectif (`clean`, `rejected`, `error`) ne doit être produit
 * sans exécution réelle d'un contrôle de sécurité enregistré. En l'absence de
 * scanner configuré, une version reste `not_scanned`.
 */
enum FileSecurityStatus: string
{
    case NotScanned = 'not_scanned';
    case Pending = 'pending';
    case Clean = 'clean';
    case Rejected = 'rejected';
    case Error = 'error';
}
