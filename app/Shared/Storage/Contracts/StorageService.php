<?php

namespace App\Shared\Storage\Contracts;

use App\Shared\Storage\Data\DocumentContentData;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentMetadataData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\DocumentVersionsData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Data\IntegrityCheckData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use App\Shared\Storage\Exceptions\DocumentDeletedException;
use App\Shared\Storage\Exceptions\DocumentNotFoundException;
use App\Shared\Storage\Exceptions\DocumentVersionNotFoundException;
use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Exceptions\StorageUnavailableException;

/**
 * Contrat public du service transverse de stockage documentaire privé.
 *
 * Les domaines consommateurs manipulent uniquement des identifiants opaques,
 * des DTO publics et des exceptions contractuelles. Aucun chemin physique
 * interne, disque Laravel ou objet de driver filesystem n'est exposé.
 */
interface StorageService
{
    /**
     * Dépose un nouveau document dans le stockage privé et crée sa version 1.
     *
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function store(DocumentUploadData $document): DocumentMetadataData;

    /**
     * Retourne les métadonnées techniques du document et de sa version courante,
     * y compris lorsqu'il est supprimé logiquement (état et date de suppression).
     *
     * @throws DocumentNotFoundException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function metadata(DocumentIdentifierData $document): DocumentMetadataData;

    /**
     * Lit le contenu d'une version documentaire, ou de la version courante lorsqu'aucune version n'est précisée.
     *
     * Un document supprimé logiquement est inaccessible en lecture de contenu.
     *
     * @throws DocumentNotFoundException
     * @throws DocumentVersionNotFoundException
     * @throws DocumentDeletedException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function read(DocumentReferenceData $reference): DocumentContentData;

    /**
     * Effectue une suppression logique du document.
     *
     * Le document passe à l'état supprimé logiquement avec une date de suppression.
     * Toutes ses versions, métadonnées, empreintes et dates de création sont conservées.
     * Aucun fichier physique n'est supprimé et aucune suppression physique n'est réalisée.
     * Un document déjà supprimé logiquement reste inchangé (suppression logique idempotente).
     *
     * @throws DocumentNotFoundException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function delete(DocumentIdentifierData $document): void;

    /**
     * Remplace un document actif par une nouvelle version tout en conservant les versions précédentes.
     *
     * Un document supprimé logiquement ne peut pas être remplacé sans opération de restauration dédiée.
     *
     * @throws DocumentNotFoundException
     * @throws DocumentDeletedException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function replace(ReplaceDocumentData $request): DocumentMetadataData;

    /**
     * Retourne la liste des versions conservées du document, y compris pour un document
     * supprimé logiquement, ordonnée par numéro de version croissant et consécutif à partir de 1.
     *
     * @throws DocumentNotFoundException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function versions(DocumentIdentifierData $document): DocumentVersionsData;

    /**
     * Contrôle l'intégrité du contenu stocké en le comparant à l'empreinte de référence.
     *
     * Consultation technique disponible sans exposer le contenu, y compris pour un document supprimé logiquement.
     *
     * @throws DocumentNotFoundException
     * @throws DocumentVersionNotFoundException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function verifyIntegrity(DocumentReferenceData $reference): IntegrityCheckData;

    /**
     * Retourne l'état du contrôle de sécurité de la version demandée.
     *
     * Consultation technique disponible sans exposer le contenu, y compris pour un document supprimé logiquement.
     *
     * @throws DocumentNotFoundException
     * @throws DocumentVersionNotFoundException
     * @throws StorageUnavailableException
     * @throws StorageOperationException
     */
    public function securityStatus(DocumentReferenceData $reference): FileSecurityStatusData;
}
