<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\DocumentVersionData;
use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentVersionDataTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    private const string VERSION_ID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    private const string CONTENT = 'contenu';

    private function checksum(): FileChecksumData
    {
        return new FileChecksumData(ChecksumAlgorithm::Sha256, hash('sha256', self::CONTENT));
    }

    private function securityStatus(): FileSecurityStatusData
    {
        return new FileSecurityStatusData(FileSecurityStatus::NotScanned);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function version(array $overrides = []): DocumentVersionData
    {
        return new DocumentVersionData(
            versionId: $overrides['versionId'] ?? self::VERSION_ID,
            documentId: $overrides['documentId'] ?? self::DOCUMENT_ID,
            versionNumber: $overrides['versionNumber'] ?? 1,
            fileName: $overrides['fileName'] ?? 'contrat.pdf',
            mimeType: $overrides['mimeType'] ?? 'application/pdf',
            sizeBytes: $overrides['sizeBytes'] ?? strlen(self::CONTENT),
            checksum: $overrides['checksum'] ?? $this->checksum(),
            securityStatus: $overrides['securityStatus'] ?? $this->securityStatus(),
            createdAt: $overrides['createdAt'] ?? new DateTimeImmutable('2027-01-01T09:00:00+01:00'),
        );
    }

    public function test_valid_version_exposes_all_metadata(): void
    {
        $createdAt = new DateTimeImmutable('2027-01-01T09:00:00+01:00');
        $version = $this->version([
            'versionNumber' => 2,
            'createdAt' => $createdAt,
        ]);

        $this->assertSame(self::VERSION_ID, $version->versionId);
        $this->assertSame(self::DOCUMENT_ID, $version->documentId);
        $this->assertSame(2, $version->versionNumber);
        $this->assertSame('contrat.pdf', $version->fileName);
        $this->assertSame('application/pdf', $version->mimeType);
        $this->assertSame(strlen(self::CONTENT), $version->sizeBytes);
        $this->assertEquals($this->checksum(), $version->checksum);
        $this->assertSame(FileSecurityStatus::NotScanned, $version->securityStatus->status);
        $this->assertSame($createdAt, $version->createdAt);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidVersions(): array
    {
        return [
            'version id invalide' => [['versionId' => 'invalide']],
            'document id invalide' => [['documentId' => 'invalide']],
            'numero zero' => [['versionNumber' => 0]],
            'numero negatif' => [['versionNumber' => -1]],
            'nom vide' => [['fileName' => '']],
            'nom avec separateur' => [['fileName' => 'dossier/contrat.pdf']],
            'nom avec antislash' => [['fileName' => 'dossier\\contrat.pdf']],
            'nom trop long' => [['fileName' => str_repeat('a', 256)]],
            'mime vide' => [['mimeType' => '']],
            'mime avec parametre' => [['mimeType' => 'application/pdf; charset=utf-8']],
            'mime majuscule' => [['mimeType' => 'APPLICATION/PDF']],
            'taille nulle' => [['sizeBytes' => 0]],
            'taille negative' => [['sizeBytes' => -1]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidVersions')]
    public function test_invalid_version_metadata_is_rejected(array $overrides): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        $this->version($overrides);
    }
}
