<?php

namespace App\Shared\Storage\Services;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Data\DocumentContentData;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentMetadataData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\DocumentVersionsData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Data\IntegrityCheckData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use App\Shared\Storage\Exceptions\StorageUnavailableException;

/**
 * Implémentation fail-closed du LOT 1 : le contrat est injectable, mais aucun
 * moteur de stockage n'est encore livré, aucune écriture, suppression logique
 * ni suppression physique n'est simulée.
 */
final class UnavailableStorageService implements StorageService
{
    public function store(DocumentUploadData $document): DocumentMetadataData
    {
        $this->unavailable();
    }

    public function metadata(DocumentIdentifierData $document): DocumentMetadataData
    {
        $this->unavailable();
    }

    public function read(DocumentReferenceData $reference): DocumentContentData
    {
        $this->unavailable();
    }

    public function delete(DocumentIdentifierData $document): void
    {
        $this->unavailable();
    }

    public function replace(ReplaceDocumentData $request): DocumentMetadataData
    {
        $this->unavailable();
    }

    public function versions(DocumentIdentifierData $document): DocumentVersionsData
    {
        $this->unavailable();
    }

    public function verifyIntegrity(DocumentReferenceData $reference): IntegrityCheckData
    {
        $this->unavailable();
    }

    public function securityStatus(DocumentReferenceData $reference): FileSecurityStatusData
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new StorageUnavailableException;
    }
}
