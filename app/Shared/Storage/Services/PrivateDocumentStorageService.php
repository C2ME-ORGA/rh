<?php

namespace App\Shared\Storage\Services;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Data\DocumentContentData;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentMetadataData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\DocumentVersionsData;
use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Data\IntegrityCheckData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Exceptions\DocumentDeletedException;
use App\Shared\Storage\Exceptions\DocumentNotFoundException;
use App\Shared\Storage\Exceptions\DocumentVersionNotFoundException;
use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Exceptions\StorageUnavailableException;
use App\Shared\Storage\Filesystem\PrivateDocumentDisk;
use App\Shared\Storage\Models\StorageDocument;
use App\Shared\Storage\Models\StorageDocumentVersion;
use App\Shared\Storage\Support\ChecksumComparator;
use App\Shared\Storage\Support\DocumentIdentifierGenerator;
use App\Shared\Storage\Support\DocumentStorageKey;
use App\Shared\Storage\Support\StorageConfiguration;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Implémentation réelle du stockage documentaire privé : disque local privé
 * pour les octets, tables dédiées pour les métadonnées et le versionnement.
 */
final class PrivateDocumentStorageService implements StorageService
{
    private const string STORE_FAILED = 'Le dépôt du document a échoué.';

    private const string STORE_COMPENSATION_FAILED = 'Le dépôt du document a échoué et la suppression compensatoire du fichier a échoué.';

    private const string REPLACE_FAILED = 'Le remplacement du document a échoué.';

    private const string REPLACE_COMPENSATION_FAILED = 'Le remplacement du document a échoué et la suppression compensatoire du fichier a échoué.';

    private const string METADATA_READ_FAILED = 'La consultation des métadonnées du document a échoué.';

    private const string READ_FAILED = 'La lecture du document a échoué.';

    private const string DELETE_FAILED = 'La suppression logique du document a échoué.';

    private const string VERSIONS_READ_FAILED = 'La consultation des versions du document a échoué.';

    private const string INTEGRITY_CHECK_FAILED = "La vérification d'intégrité du document a échoué.";

    private const string SECURITY_STATUS_READ_FAILED = 'La consultation du statut de sécurité du document a échoué.';

    private const string INCONSISTENT_METADATA = 'Les métadonnées du document sont incohérentes.';

    private const string INCONSISTENT_CONTENT = 'Le contenu stocké du document est incohérent.';

    public function __construct(
        private readonly PrivateDocumentDisk $disk,
        private readonly StorageDocumentStore $documents,
        private readonly StorageConfiguration $configuration,
        private readonly DocumentIdentifierGenerator $identifiers,
    ) {}

    public function store(DocumentUploadData $document): DocumentMetadataData
    {
        $this->disk->assertAvailable();

        $sizeBytes = strlen($document->contents);
        $this->configuration->assertAcceptableSize($sizeBytes);
        $checksum = hash(ChecksumAlgorithm::Sha256->value, $document->contents);

        $documentId = strtolower($this->identifiers->newDocumentId());
        $versionId = strtolower($this->identifiers->newVersionId());
        $storageKey = DocumentStorageKey::forVersion($documentId, $versionId);

        $this->disk->writeNew($storageKey, $document->contents);

        try {
            return DB::transaction(function () use (
                $document,
                $documentId,
                $versionId,
                $sizeBytes,
                $checksum,
                $storageKey,
            ): DocumentMetadataData {
                $now = $this->now();
                $storedDocument = $this->documents->insertDocument($documentId, $now);
                $this->documents->insertVersion(
                    $versionId,
                    $documentId,
                    1,
                    $document->fileName,
                    $document->mimeType,
                    $sizeBytes,
                    $storageKey,
                    $checksum,
                    $now,
                );
                $this->documents->setCurrentVersion($storedDocument, $versionId, 1, $now);

                return $this->documents->metadataForDocument($documentId);
            });
        } catch (Throwable) {
            $this->failWithCompensation(
                $storageKey,
                self::STORE_FAILED,
                self::STORE_COMPENSATION_FAILED,
            );
        }
    }

    public function metadata(DocumentIdentifierData $document): DocumentMetadataData
    {
        $this->disk->assertAvailable();
        $documentId = strtolower($document->documentId);

        try {
            return DB::transaction(
                fn (): DocumentMetadataData => $this->documents->metadataForDocument($documentId),
            );
        } catch (DocumentNotFoundException|StorageOperationException|StorageUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new StorageOperationException(self::METADATA_READ_FAILED);
        }
    }

    public function read(DocumentReferenceData $reference): DocumentContentData
    {
        $this->disk->assertAvailable();
        $documentId = strtolower($reference->documentId);

        try {
            return DB::transaction(function () use ($documentId, $reference): DocumentContentData {
                $document = $this->documents->findDocument($documentId);

                if (! $document instanceof StorageDocument) {
                    throw new DocumentNotFoundException;
                }

                if ($document->status === DocumentStatus::LogicallyDeleted) {
                    throw new DocumentDeletedException;
                }

                $version = $this->resolveVersion($document, $reference->versionNumber);

                if (! $version instanceof StorageDocumentVersion) {
                    throw new DocumentVersionNotFoundException;
                }

                $versionData = $this->documents->toVersionData($version);
                $contents = $this->disk->read($version->storage_key);

                if (
                    strlen($contents) !== $versionData->sizeBytes
                    || ! hash_equals(
                        $versionData->checksum->hash,
                        hash($versionData->checksum->algorithm->value, $contents),
                    )
                ) {
                    throw new StorageOperationException(self::INCONSISTENT_CONTENT);
                }

                return new DocumentContentData($versionData, $contents);
            });
        } catch (DocumentNotFoundException|DocumentVersionNotFoundException|DocumentDeletedException|StorageOperationException|StorageUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new StorageOperationException(self::READ_FAILED);
        }
    }

    public function delete(DocumentIdentifierData $document): void
    {
        $this->disk->assertAvailable();
        $documentId = strtolower($document->documentId);

        try {
            DB::transaction(function () use ($documentId): void {
                $storedDocument = $this->documents->findDocumentForUpdate($documentId);

                if (! $storedDocument instanceof StorageDocument) {
                    throw new DocumentNotFoundException;
                }

                if ($storedDocument->status === DocumentStatus::LogicallyDeleted) {
                    return;
                }

                $currentVersion = $this->documents->findCurrentVersion($storedDocument);

                if (! $currentVersion instanceof StorageDocumentVersion) {
                    throw new StorageOperationException(self::INCONSISTENT_METADATA);
                }

                $deletedAt = $this->now(
                    $this->dateTimeValue($storedDocument->created_at),
                    $this->dateTimeValue($storedDocument->updated_at),
                    $this->dateTimeValue($currentVersion->created_at),
                );

                $this->documents->logicallyDelete($storedDocument, $deletedAt);
            });
        } catch (DocumentNotFoundException|StorageOperationException|StorageUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new StorageOperationException(self::DELETE_FAILED);
        }
    }

    public function replace(ReplaceDocumentData $request): DocumentMetadataData
    {
        $this->disk->assertAvailable();

        $upload = $request->newVersion;
        $documentId = strtolower($request->document->documentId);
        $sizeBytes = strlen($upload->contents);
        $this->configuration->assertAcceptableSize($sizeBytes);
        $checksum = hash(ChecksumAlgorithm::Sha256->value, $upload->contents);

        $versionId = strtolower($this->identifiers->newVersionId());
        $storageKey = DocumentStorageKey::forVersion($documentId, $versionId);
        $written = false;

        try {
            return DB::transaction(function () use (
                $documentId,
                $versionId,
                $storageKey,
                $upload,
                $sizeBytes,
                $checksum,
                &$written,
            ): DocumentMetadataData {
                $storedDocument = $this->documents->findDocumentForUpdate($documentId);

                if (! $storedDocument instanceof StorageDocument) {
                    throw new DocumentNotFoundException;
                }

                if ($storedDocument->status === DocumentStatus::LogicallyDeleted) {
                    throw new DocumentDeletedException;
                }

                $currentVersion = $this->documents->findCurrentVersion($storedDocument);

                if (! $currentVersion instanceof StorageDocumentVersion) {
                    throw new StorageOperationException(self::INCONSISTENT_METADATA);
                }

                if ((int) $currentVersion->version_number !== (int) $storedDocument->version_count) {
                    throw new StorageOperationException(self::INCONSISTENT_METADATA);
                }

                $nextVersionNumber = (int) $storedDocument->version_count + 1;
                $now = $this->now(
                    $this->dateTimeValue($storedDocument->created_at),
                    $this->dateTimeValue($storedDocument->updated_at),
                    $this->dateTimeValue($currentVersion->created_at),
                );

                $this->disk->writeNew($storageKey, $upload->contents);
                $written = true;

                $this->documents->insertVersion(
                    $versionId,
                    $documentId,
                    $nextVersionNumber,
                    $upload->fileName,
                    $upload->mimeType,
                    $sizeBytes,
                    $storageKey,
                    $checksum,
                    $now,
                );
                $this->documents->setCurrentVersion(
                    $storedDocument,
                    $versionId,
                    $nextVersionNumber,
                    $now,
                );

                return $this->documents->metadataForDocument($documentId);
            });
        } catch (Throwable $exception) {
            if ($exception instanceof DocumentNotFoundException || $exception instanceof DocumentDeletedException) {
                throw $exception;
            }

            if (! $written) {
                if (
                    $exception instanceof StorageUnavailableException
                    || $exception instanceof StorageOperationException
                ) {
                    throw $exception;
                }

                throw new StorageOperationException(self::REPLACE_FAILED);
            }

            $this->failWithCompensation(
                $storageKey,
                self::REPLACE_FAILED,
                self::REPLACE_COMPENSATION_FAILED,
            );
        }
    }

    public function versions(DocumentIdentifierData $document): DocumentVersionsData
    {
        $this->disk->assertAvailable();
        $documentId = strtolower($document->documentId);

        try {
            return DB::transaction(function () use ($documentId): DocumentVersionsData {
                $storedDocument = $this->documents->findDocument($documentId);

                if (! $storedDocument instanceof StorageDocument) {
                    throw new DocumentNotFoundException;
                }

                $versions = [];

                foreach ($this->documents->listVersions($documentId) as $version) {
                    $versions[] = $this->documents->toVersionData($version);
                }

                return new DocumentVersionsData($documentId, $versions);
            });
        } catch (DocumentNotFoundException|StorageOperationException|StorageUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new StorageOperationException(self::VERSIONS_READ_FAILED);
        }
    }

    public function verifyIntegrity(DocumentReferenceData $reference): IntegrityCheckData
    {
        $this->disk->assertAvailable();
        $documentId = strtolower($reference->documentId);

        try {
            return DB::transaction(function () use ($documentId, $reference): IntegrityCheckData {
                $storedDocument = $this->documents->findDocument($documentId);

                if (! $storedDocument instanceof StorageDocument) {
                    throw new DocumentNotFoundException;
                }

                $version = $this->resolveVersion($storedDocument, $reference->versionNumber);

                if (! $version instanceof StorageDocumentVersion) {
                    throw new DocumentVersionNotFoundException;
                }

                $versionData = $this->documents->toVersionData($version);
                $contents = $this->disk->read($version->storage_key);
                $actualChecksum = new FileChecksumData(
                    ChecksumAlgorithm::Sha256,
                    hash(ChecksumAlgorithm::Sha256->value, $contents),
                );

                return new IntegrityCheckData(
                    documentId: $documentId,
                    versionNumber: $versionData->versionNumber,
                    expectedChecksum: $versionData->checksum,
                    actualChecksum: $actualChecksum,
                    status: ChecksumComparator::statusFor(
                        $versionData->checksum->hash,
                        $actualChecksum->hash,
                    ),
                    checkedAt: $this->now(),
                );
            });
        } catch (DocumentNotFoundException|DocumentVersionNotFoundException|StorageOperationException|StorageUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new StorageOperationException(self::INTEGRITY_CHECK_FAILED);
        }
    }

    public function securityStatus(DocumentReferenceData $reference): FileSecurityStatusData
    {
        $this->disk->assertAvailable();
        $documentId = strtolower($reference->documentId);

        try {
            return DB::transaction(function () use ($documentId, $reference): FileSecurityStatusData {
                $storedDocument = $this->documents->findDocument($documentId);

                if (! $storedDocument instanceof StorageDocument) {
                    throw new DocumentNotFoundException;
                }

                $version = $this->resolveVersion($storedDocument, $reference->versionNumber);

                if (! $version instanceof StorageDocumentVersion) {
                    throw new DocumentVersionNotFoundException;
                }

                return $this->documents->toVersionData($version)->securityStatus;
            });
        } catch (DocumentNotFoundException|DocumentVersionNotFoundException|StorageOperationException|StorageUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new StorageOperationException(self::SECURITY_STATUS_READ_FAILED);
        }
    }

    private function resolveVersion(
        StorageDocument $document,
        ?int $versionNumber,
    ): ?StorageDocumentVersion {
        if ($versionNumber === null) {
            return $this->documents->findCurrentVersion($document);
        }

        return $this->documents->findVersionByNumber($document->id, $versionNumber);
    }

    private function failWithCompensation(
        string $storageKey,
        string $operationFailureMessage,
        string $compensationFailureMessage,
    ): never {
        $initial = new StorageOperationException($operationFailureMessage);

        try {
            $this->disk->deleteIfPresent($storageKey);
        } catch (Throwable) {
            throw new StorageOperationException($compensationFailureMessage, 0, $initial);
        }

        throw $initial;
    }

    private function now(DateTimeImmutable ...$notBefore): CarbonImmutable
    {
        $now = CarbonImmutable::now()->startOfSecond();

        foreach ($notBefore as $value) {
            $candidate = CarbonImmutable::instance($value)->startOfSecond();

            if ($candidate->greaterThan($now)) {
                $now = $candidate;
            }
        }

        return $now;
    }

    private function dateTimeValue(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        throw new StorageOperationException(self::INCONSISTENT_METADATA);
    }
}
