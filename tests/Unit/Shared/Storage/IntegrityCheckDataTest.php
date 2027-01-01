<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\IntegrityCheckData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\IntegrityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use App\Shared\Storage\Support\ChecksumComparator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class IntegrityCheckDataTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    private function checksum(string $content): FileChecksumData
    {
        return new FileChecksumData(ChecksumAlgorithm::Sha256, hash('sha256', $content));
    }

    public function test_matching_checksums_produce_valid_status(): void
    {
        $checksum = $this->checksum('contenu');
        $checkedAt = new DateTimeImmutable('2027-01-01T10:00:00+01:00');

        $result = new IntegrityCheckData(
            documentId: self::DOCUMENT_ID,
            versionNumber: 1,
            expectedChecksum: $checksum,
            actualChecksum: $checksum,
            status: IntegrityStatus::Valid,
            checkedAt: $checkedAt,
        );

        $this->assertSame(self::DOCUMENT_ID, $result->documentId);
        $this->assertSame(1, $result->versionNumber);
        $this->assertSame($checksum, $result->expectedChecksum);
        $this->assertSame($checksum, $result->actualChecksum);
        $this->assertSame(IntegrityStatus::Valid, $result->status);
        $this->assertSame($checkedAt, $result->checkedAt);
    }

    public function test_different_checksums_produce_mismatch_status(): void
    {
        $result = new IntegrityCheckData(
            documentId: self::DOCUMENT_ID,
            versionNumber: 2,
            expectedChecksum: $this->checksum('contenu'),
            actualChecksum: $this->checksum('contenu altere'),
            status: IntegrityStatus::Mismatch,
            checkedAt: new DateTimeImmutable('2027-01-01T10:00:00+01:00'),
        );

        $this->assertSame(IntegrityStatus::Mismatch, $result->status);
    }

    public function test_status_must_match_different_checksums(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new IntegrityCheckData(
            documentId: self::DOCUMENT_ID,
            versionNumber: 1,
            expectedChecksum: $this->checksum('contenu'),
            actualChecksum: $this->checksum('contenu altere'),
            status: IntegrityStatus::Valid,
            checkedAt: new DateTimeImmutable('2027-01-01T10:00:00+01:00'),
        );
    }

    public function test_status_must_match_identical_checksums(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new IntegrityCheckData(
            documentId: self::DOCUMENT_ID,
            versionNumber: 1,
            expectedChecksum: $this->checksum('contenu'),
            actualChecksum: $this->checksum('contenu'),
            status: IntegrityStatus::Mismatch,
            checkedAt: new DateTimeImmutable('2027-01-01T10:00:00+01:00'),
        );
    }

    public function test_incompatible_algorithm_identifiers_are_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        ChecksumComparator::assertSameAlgorithm(ChecksumAlgorithm::Sha256->value, 'sha512');
    }

    public function test_integrity_check_uses_checksum_comparator(): void
    {
        $this->assertSame(
            IntegrityStatus::Valid,
            ChecksumComparator::statusFor(
                hash('sha256', 'contenu'),
                hash('sha256', 'contenu'),
            ),
        );
        $this->assertSame(
            IntegrityStatus::Mismatch,
            ChecksumComparator::statusFor(
                hash('sha256', 'contenu'),
                hash('sha256', 'contenu altere'),
            ),
        );
    }

    public function test_invalid_document_id_is_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new IntegrityCheckData(
            documentId: 'invalide',
            versionNumber: 1,
            expectedChecksum: $this->checksum('contenu'),
            actualChecksum: $this->checksum('contenu'),
            status: IntegrityStatus::Valid,
            checkedAt: new DateTimeImmutable('2027-01-01T10:00:00+01:00'),
        );
    }

    public function test_non_positive_version_number_is_rejected(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new IntegrityCheckData(
            documentId: self::DOCUMENT_ID,
            versionNumber: 0,
            expectedChecksum: $this->checksum('contenu'),
            actualChecksum: $this->checksum('contenu'),
            status: IntegrityStatus::Valid,
            checkedAt: new DateTimeImmutable('2027-01-01T10:00:00+01:00'),
        );
    }
}
