<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\DocumentMetadataData;
use App\Shared\Storage\Data\DocumentVersionData;
use App\Shared\Storage\Data\DocumentVersionsData;
use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class DocumentMetadataDataTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    private const string OTHER_DOCUMENT_ID = '123e4567-e89b-42d3-a456-426614174000';

    private const string VERSION_ID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    private function version(
        ?string $documentId = null,
        int $versionNumber = 1,
        ?DateTimeImmutable $createdAt = null,
    ): DocumentVersionData {
        $content = 'contenu';

        return new DocumentVersionData(
            versionId: self::VERSION_ID,
            documentId: $documentId ?? self::DOCUMENT_ID,
            versionNumber: $versionNumber,
            fileName: 'contrat.pdf',
            mimeType: 'application/pdf',
            sizeBytes: strlen($content),
            checksum: new FileChecksumData(ChecksumAlgorithm::Sha256, hash('sha256', $content)),
            securityStatus: new FileSecurityStatusData(FileSecurityStatus::NotScanned),
            createdAt: $createdAt ?? new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    private function metadata(
        string $documentId = self::DOCUMENT_ID,
        int $versionCount = 1,
        ?DocumentVersionData $currentVersion = null,
        ?DateTimeImmutable $createdAt = null,
        ?DateTimeImmutable $updatedAt = null,
        DocumentStatus $status = DocumentStatus::Active,
        ?DateTimeImmutable $deletedAt = null,
    ): DocumentMetadataData {
        $createdAt ??= new DateTimeImmutable('2027-01-01T09:00:00+01:00');
        $currentVersion ??= $this->version(
            documentId: $documentId,
            versionNumber: max(1, $versionCount),
            createdAt: $updatedAt ?? $createdAt,
        );
        $updatedAt ??= $createdAt;

        return new DocumentMetadataData(
            documentId: $documentId,
            versionCount: $versionCount,
            currentVersion: $currentVersion,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            status: $status,
            deletedAt: $deletedAt,
        );
    }

    public function test_valid_active_metadata_exposes_document_and_current_version(): void
    {
        $createdAt = new DateTimeImmutable('2027-01-01T09:00:00+01:00');
        $updatedAt = new DateTimeImmutable('2027-01-02T09:00:00+01:00');
        $version = $this->version(versionNumber: 2, createdAt: $updatedAt);

        $metadata = $this->metadata(
            versionCount: 2,
            currentVersion: $version,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );

        $this->assertSame(self::DOCUMENT_ID, $metadata->documentId);
        $this->assertSame(2, $metadata->versionCount);
        $this->assertSame($version, $metadata->currentVersion);
        $this->assertSame($createdAt, $metadata->createdAt);
        $this->assertSame($updatedAt, $metadata->updatedAt);
        $this->assertSame(DocumentStatus::Active, $metadata->status);
        $this->assertNull($metadata->deletedAt);
        $this->assertFalse($metadata->isDeleted());
    }

    public function test_valid_logically_deleted_metadata_keeps_current_version_and_deletion_date(): void
    {
        $createdAt = new DateTimeImmutable('2027-01-01T09:00:00+01:00');
        $versionCreatedAt = new DateTimeImmutable('2027-01-02T09:00:00+01:00');
        $deletedAt = new DateTimeImmutable('2027-01-03T09:00:00+01:00');
        $version = $this->version(versionNumber: 2, createdAt: $versionCreatedAt);

        $metadata = $this->metadata(
            versionCount: 2,
            currentVersion: $version,
            createdAt: $createdAt,
            updatedAt: $deletedAt,
            status: DocumentStatus::LogicallyDeleted,
            deletedAt: $deletedAt,
        );

        $this->assertSame(2, $metadata->versionCount);
        $this->assertSame($version, $metadata->currentVersion);
        $this->assertSame($versionCreatedAt, $metadata->currentVersion->createdAt);
        $this->assertSame($createdAt, $metadata->createdAt);
        $this->assertSame($deletedAt, $metadata->updatedAt);
        $this->assertSame(DocumentStatus::LogicallyDeleted, $metadata->status);
        $this->assertSame($deletedAt, $metadata->deletedAt);
        $this->assertTrue($metadata->isDeleted());
    }

    public function test_metadata_rejects_invalid_document_id(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(documentId: 'invalide');
    }

    public function test_metadata_rejects_zero_version_count(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentMetadataData(
            documentId: self::DOCUMENT_ID,
            versionCount: 0,
            currentVersion: $this->version(),
            createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    public function test_metadata_rejects_current_version_from_another_document(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(currentVersion: $this->version(documentId: self::OTHER_DOCUMENT_ID));
    }

    public function test_metadata_rejects_current_version_above_version_count(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            versionCount: 1,
            currentVersion: $this->version(versionNumber: 2),
        );
    }

    public function test_metadata_rejects_current_version_not_matching_last_version(): void
    {
        $createdAt = new DateTimeImmutable('2027-01-01T09:00:00+01:00');
        $updatedAt = new DateTimeImmutable('2027-01-02T09:00:00+01:00');

        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            versionCount: 3,
            currentVersion: $this->version(versionNumber: 2, createdAt: $updatedAt),
            createdAt: $createdAt,
            updatedAt: $updatedAt,
        );
    }

    public function test_metadata_rejects_updated_at_before_created_at(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            createdAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    public function test_metadata_rejects_current_version_created_before_document(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            createdAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-03T09:00:00+01:00'),
            currentVersion: $this->version(
                createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
            ),
        );
    }

    public function test_metadata_rejects_current_version_created_after_updated_at(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
            currentVersion: $this->version(
                createdAt: new DateTimeImmutable('2027-01-03T09:00:00+01:00'),
            ),
        );
    }

    public function test_metadata_rejects_active_document_with_deletion_date(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            deletedAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
        );
    }

    public function test_metadata_rejects_deleted_document_without_deletion_date(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(status: DocumentStatus::LogicallyDeleted);
    }

    public function test_metadata_rejects_deletion_date_before_document_creation(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            createdAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-04T09:00:00+01:00'),
            currentVersion: $this->version(
                createdAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
            ),
            status: DocumentStatus::LogicallyDeleted,
            deletedAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    public function test_metadata_rejects_deletion_date_before_last_version_creation(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-04T09:00:00+01:00'),
            currentVersion: $this->version(
                versionNumber: 2,
                createdAt: new DateTimeImmutable('2027-01-03T09:00:00+01:00'),
            ),
            versionCount: 2,
            status: DocumentStatus::LogicallyDeleted,
            deletedAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
        );
    }

    public function test_metadata_rejects_deletion_date_after_updated_at(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->metadata(
            createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
            updatedAt: new DateTimeImmutable('2027-01-02T09:00:00+01:00'),
            status: DocumentStatus::LogicallyDeleted,
            deletedAt: new DateTimeImmutable('2027-01-03T09:00:00+01:00'),
        );
    }

    public function test_versions_collection_is_independent_from_metadata_dto(): void
    {
        $metadata = $this->metadata();
        $versions = new DocumentVersionsData($metadata->documentId, [$metadata->currentVersion]);

        $this->assertSame([$metadata->currentVersion], $versions->versions);
    }
}
