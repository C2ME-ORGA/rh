<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\DocumentVersionData;
use App\Shared\Storage\Data\DocumentVersionsData;
use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class DocumentVersionsDataTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    private const string OTHER_DOCUMENT_ID = '123e4567-e89b-42d3-a456-426614174000';

    private function version(
        string $versionId = '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
        string $documentId = self::DOCUMENT_ID,
        int $versionNumber = 1,
    ): DocumentVersionData {
        $content = 'contenu';

        return new DocumentVersionData(
            versionId: $versionId,
            documentId: $documentId,
            versionNumber: $versionNumber,
            fileName: 'contrat.pdf',
            mimeType: 'application/pdf',
            sizeBytes: strlen($content),
            checksum: new FileChecksumData(ChecksumAlgorithm::Sha256, hash('sha256', $content)),
            securityStatus: new FileSecurityStatusData(FileSecurityStatus::NotScanned),
            createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    public function test_valid_versions_list_exposes_versions_in_ascending_order(): void
    {
        $version1 = $this->version();
        $version2 = $this->version('6ba7b811-9dad-11d1-80b4-00c04fd430c8', versionNumber: 2);

        $versions = new DocumentVersionsData(self::DOCUMENT_ID, [$version1, $version2]);

        $this->assertSame(self::DOCUMENT_ID, $versions->documentId);
        $this->assertSame([$version1, $version2], $versions->versions);
        $this->assertSame([1, 2], array_map(
            static fn (DocumentVersionData $version): int => $version->versionNumber,
            $versions->versions,
        ));
    }

    public function test_versions_list_rejects_empty_list(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, []);
    }

    public function test_versions_list_rejects_non_list_array(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, ['v1' => $this->version()]);
    }

    public function test_versions_list_rejects_invalid_element_type(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, ['version']);
    }

    public function test_versions_list_rejects_version_from_another_document(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(
            self::DOCUMENT_ID,
            [$this->version(documentId: self::OTHER_DOCUMENT_ID)],
        );
    }

    public function test_versions_list_rejects_duplicate_version_number(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, [
            $this->version(),
            $this->version('6ba7b811-9dad-11d1-80b4-00c04fd430c8', versionNumber: 1),
        ]);
    }

    public function test_versions_list_rejects_duplicate_version_id(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, [
            $this->version(),
            $this->version(versionNumber: 2),
        ]);
    }

    public function test_versions_list_rejects_missing_first_version(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, [
            $this->version(versionNumber: 2),
        ]);
    }

    public function test_versions_list_rejects_missing_intermediate_version(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, [
            $this->version(versionNumber: 1),
            $this->version('6ba7b811-9dad-11d1-80b4-00c04fd430c8', versionNumber: 3),
        ]);
    }

    public function test_versions_list_rejects_versions_out_of_order(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData(self::DOCUMENT_ID, [
            $this->version('6ba7b811-9dad-11d1-80b4-00c04fd430c8', versionNumber: 2),
            $this->version(versionNumber: 1),
        ]);
    }

    public function test_versions_list_rejects_invalid_document_id(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentVersionsData('invalide', [$this->version()]);
    }
}
