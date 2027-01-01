<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentReferenceDataTest extends TestCase
{
    private const string UUID = '550e8400-e29b-41d4-a716-446655440000';

    public function test_valid_identifier_exposes_document_id(): void
    {
        $identifier = new DocumentIdentifierData(self::UUID);

        $this->assertSame(self::UUID, $identifier->documentId);
    }

    public function test_identifier_accepts_uppercase_uuid(): void
    {
        $uuid = strtoupper(self::UUID);
        $identifier = new DocumentIdentifierData($uuid);

        $this->assertSame($uuid, $identifier->documentId);
    }

    public function test_identifier_is_immutable(): void
    {
        $identifier = new DocumentIdentifierData(self::UUID);

        $this->expectException(Error::class);

        $identifier->documentId = '123e4567-e89b-42d3-a456-426614174000';
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdentifiers(): array
    {
        return [
            'vide' => [''],
            'non uuid' => ['document-1'],
            'trop court' => ['550e8400-e29b-41d4-a716-44665544000'],
            'retour ligne' => [self::UUID."\n"],
            'caractere non hexadecimal' => ['550e8400-e29b-41d4-a716-44665544000z'],
        ];
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_identifiers_are_rejected(string $documentId): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentIdentifierData($documentId);
    }

    public function test_reference_without_version_targets_current_version(): void
    {
        $reference = new DocumentReferenceData(self::UUID);

        $this->assertSame(self::UUID, $reference->documentId);
        $this->assertNull($reference->versionNumber);
    }

    public function test_reference_accepts_positive_version_number(): void
    {
        $reference = new DocumentReferenceData(self::UUID, 3);

        $this->assertSame(3, $reference->versionNumber);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidVersionNumbers(): array
    {
        return [
            'zero' => [0],
            'negatif' => [-1],
        ];
    }

    #[DataProvider('invalidVersionNumbers')]
    public function test_reference_rejects_non_positive_version_number(int $versionNumber): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentReferenceData(self::UUID, $versionNumber);
    }

    public function test_reference_rejects_invalid_document_id(): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new DocumentReferenceData('invalide', 1);
    }
}
