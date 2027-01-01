<?php

namespace App\Shared\Storage\Security;

use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\FileSecurityStatusData;

/**
 * Port interne d'intégration future d'un moteur d'analyse antivirus.
 *
 * Aucune implémentation ni aucun binding n'est fourni dans le socle RC-247
 * LOT 1. Un statut effectif ne pourra être produit que par un contrôle
 * réellement exécuté ; aucun mécanisme de simulation n'est autorisé.
 */
interface FileSecurityScanner
{
    public function scan(DocumentUploadData $document): FileSecurityStatusData;
}
