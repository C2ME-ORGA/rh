<?php

namespace App\Shared\Storage\Services;

use App\Shared\Storage\Data\DocumentMetadataData;
use App\Shared\Storage\Data\DocumentVersionData;
use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\DocumentNotFoundException;
use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Models\StorageDocument;
use App\Shared\Storage\Models\StorageDocumentVersion;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * Persistance interne des documents et versions, sans exposition de modèles
 * ou d'objets SQL dans le contrat public StorageService.
 */
final class StorageDocumentStore
{
    public function findDocument(string $documentId): ?StorageDocument
    {
        return StorageDocument::query()->find($documentId);
    }

    public function findDocumentForUpdate(string $documentId): ?StorageDocument
    {
        return StorageDocument::query()
            ->whereKey($documentId)
            ->lockForUpdate()
            ->first();
    }

    public function findCurrentVersion(StorageDocument $document): ?StorageDocumentVersion
    {
        if ($document->current_version_id === null) {
            return null;
        }

        $version = StorageDocumentVersion::query()->find($document->current_version_id);

        if (! $version instanceof StorageDocumentVersion || $version->document_id !== $document->id) {
            return null;
        }

        return $version;
    }

    public function findVersionByNumber(string $documentId, int $versionNumber): ?StorageDocumentVersion
    {
        return StorageDocumentVersion::query()
            ->where('document_id', $documentId)
            ->where('version_number', $versionNumber)
            ->first();
    }

    /**
     * @return list<StorageDocumentVersion>
     */
    public function listVersions(string $documentId): array
    {
        return array_values(
            StorageDocumentVersion::query()
                ->where('document_id', $documentId)
                ->orderBy('version_number')
                ->get()
                ->all(),
        );
    }

    public function insertDocument(string $documentId, DateTimeImmutable $createdAt): StorageDocument
    {
        $document = new StorageDocument;
        $document->id = $documentId;
        $document->status = DocumentStatus::Active;
        $document->current_version_id = null;
        $document->version_count = 1;
        $document->created_at = $createdAt;
        $document->updated_at = $createdAt;
        $document->deleted_at = null;

        if (! $document->save()) {
            throw new StorageOperationException('Le dépôt du document a échoué.');
        }

        return $document;
    }

    public function insertVersion(
        string $versionId,
        string $documentId,
        int $versionNumber,
        string $fileName,
        string $mimeType,
        int $sizeBytes,
        string $storageKey,
        string $checksum,
        DateTimeImmutable $createdAt,
    ): StorageDocumentVersion {
        $version = new StorageDocumentVersion;
        $version->id = $versionId;
        $version->document_id = $documentId;
        $version->version_number = $versionNumber;
        $version->file_name = $fileName;
        $version->mime_type = $mimeType;
        $version->size_bytes = $sizeBytes;
        $version->storage_key = $storageKey;
        $version->checksum = $checksum;
        $version->security_status = FileSecurityStatus::NotScanned;
        $version->security_checked_at = null;
        $version->created_at = $createdAt;

        if (! $version->save()) {
            throw new StorageOperationException('Le dépôt du document a échoué.');
        }

        return $version;
    }

    public function setCurrentVersion(
        StorageDocument $document,
        string $versionId,
        int $versionCount,
        DateTimeImmutable $updatedAt,
    ): void {
        $document->current_version_id = $versionId;
        $document->version_count = $versionCount;
        $document->updated_at = $updatedAt;

        if (! $document->save()) {
            throw new StorageOperationException('La mise à jour du document a échoué.');
        }
    }

    public function logicallyDelete(StorageDocument $document, DateTimeImmutable $deletedAt): void
    {
        $document->status = DocumentStatus::LogicallyDeleted;
        $document->deleted_at = $deletedAt;
        $document->updated_at = $deletedAt;

        if (! $document->save()) {
            throw new StorageOperationException('La suppression logique du document a échoué.');
        }
    }

    public function metadataForDocument(string $documentId): DocumentMetadataData
    {
        $document = $this->findDocument($documentId);

        if (! $document instanceof StorageDocument) {
            throw new DocumentNotFoundException;
        }

        $currentVersion = $this->findCurrentVersion($document);

        if (! $currentVersion instanceof StorageDocumentVersion) {
            throw new StorageOperationException('Les métadonnées du document sont incohérentes.');
        }

        return $this->toMetadataData($document, $currentVersion);
    }

    public function toMetadataData(
        StorageDocument $document,
        StorageDocumentVersion $currentVersion,
    ): DocumentMetadataData {
        return new DocumentMetadataData(
            documentId: $document->id,
            versionCount: (int) $document->version_count,
            currentVersion: $this->toVersionData($currentVersion),
            createdAt: $this->dateTimeValue($document->created_at),
            updatedAt: $this->dateTimeValue($document->updated_at),
            status: $this->documentStatusValue($document->status),
            deletedAt: $document->deleted_at === null
                ? null
                : $this->dateTimeValue($document->deleted_at),
        );
    }

    public function toVersionData(StorageDocumentVersion $version): DocumentVersionData
    {
        return new DocumentVersionData(
            versionId: $version->id,
            documentId: $version->document_id,
            versionNumber: (int) $version->version_number,
            fileName: $version->file_name,
            mimeType: $version->mime_type,
            sizeBytes: (int) $version->size_bytes,
            checksum: new FileChecksumData(
                ChecksumAlgorithm::Sha256,
                $version->checksum,
            ),
            securityStatus: new FileSecurityStatusData(
                $this->securityStatusValue($version->security_status),
                $version->security_checked_at === null
                    ? null
                    : $this->dateTimeValue($version->security_checked_at),
            ),
            createdAt: $this->dateTimeValue($version->created_at),
        );
    }

    private function documentStatusValue(mixed $value): DocumentStatus
    {
        if ($value instanceof DocumentStatus) {
            return $value;
        }

        try {
            return DocumentStatus::from((string) $value);
        } catch (Throwable) {
            throw new StorageOperationException('Les métadonnées du document sont incohérentes.');
        }
    }

    private function securityStatusValue(mixed $value): FileSecurityStatus
    {
        if ($value instanceof FileSecurityStatus) {
            return $value;
        }

        try {
            return FileSecurityStatus::from((string) $value);
        } catch (Throwable) {
            throw new StorageOperationException('Les métadonnées du document sont incohérentes.');
        }
    }

    private function dateTimeValue(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return new DateTimeImmutable($value);
            } catch (Throwable) {
                throw new StorageOperationException('Les métadonnées du document sont incohérentes.');
            }
        }

        throw new StorageOperationException('Les métadonnées du document sont incohérentes.');
    }
}
