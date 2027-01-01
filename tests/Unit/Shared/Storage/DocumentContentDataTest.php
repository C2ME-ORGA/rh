<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\DocumentContentData;
use App\Shared\Storage\Data\DocumentVersionData;
use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class DocumentContentDataTest extends TestCase
{
    private const string CONTENT = '%PDF-1.4';

    private function version(
        string $content = self::CONTENT,
        ?string $checksumOverride = null,
        ?int $sizeOverride = null,
    ): DocumentVersionData {
        return new DocumentVersionData(
            versionId: '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
            documentId: '550e8400-e29b-41d4-a716-446655440000',
            versionNumber: 1,
            fileName: 'contrat.pdf',
            mimeType: 'application/pdf',
            sizeBytes: $sizeOverride ?? strlen($content),
            checksum: new FileChecksumData(
                ChecksumAlgorithm::Sha256,
                $checksumOverride ?? hash('sha256', $content),
            ),
            securityStatus: new FileSecurityStatusData(FileSecurityStatus::NotScanned),
            createdAt: new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    public function test_valid_content_exposes_version_and_contents(): void
    {
        $version = $this->version();
        $document = new DocumentContentData($version, self::CONTENT);

        $this->assertSame($version, $document->version);
        $this->assertSame(self::CONTENT, $document->contents);
    }

    public function test_binary_contents_are_accepted_without_text_processing(): void
    {
        $binary = "\x00\xFF\xFE\x80\n\r\t\x01";
        $version = $this->version(content: $binary);
        $document = new DocumentContentData($version, $binary);

        $this->assertSame($binary, $document->contents);
        $this->assertSame(strlen($binary), $document->version->sizeBytes);
    }

    public function test_empty_contents_are_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentContentData($this->version(), '');
    }

    public function test_contents_size_mismatch_is_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentContentData($this->version(sizeOverride: 999), self::CONTENT);
    }

    public function test_contents_checksum_mismatch_is_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentContentData($this->version(checksumOverride: hash('sha256', 'autre')), self::CONTENT);
    }
}
