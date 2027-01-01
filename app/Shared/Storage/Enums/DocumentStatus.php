<?php

namespace App\Shared\Storage\Enums;

/**
 * État technique public d'un document.
 *
 * Un document supprimé logiquement conserve toutes ses versions et ses
 * métadonnées ; il n'est jamais supprimé physiquement par cette transition.
 */
enum DocumentStatus: string
{
    case Active = 'active';
    case LogicallyDeleted = 'logically_deleted';
}
