<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\FileChecksumData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileChecksumDataTest extends TestCase
{
    public function test_valid_sha256_checksum_exposes_algorithm_and_hash(): void
    {
        $hash = hash('sha256', 'contenu');
        $checksum = new FileChecksumData(ChecksumAlgorithm::Sha256, $hash);

        $this->assertSame(ChecksumAlgorithm::Sha256, $checksum->algorithm);
        $this->assertSame($hash, $checksum->hash);
    }

    public function test_checksum_is_immutable(): void
    {
        $checksum = new FileChecksumData(ChecksumAlgorithm::Sha256, hash('sha256', 'contenu'));

        $this->expectException(Error::class);

        $checksum->hash = hash('sha256', 'autre');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHashes(): array
    {
        return [
            'vide' => [''],
            'trop court' => [str_repeat('a', 63)],
            'trop long' => [str_repeat('a', 65)],
            'majuscules' => [strtoupper(hash('sha256', 'contenu'))],
            'non hexadecimal' => [str_repeat('g', 64)],
            'retour ligne' => [hash('sha256', 'contenu')."\n"],
        ];
    }

    #[DataProvider('invalidHashes')]
    public function test_invalid_hashes_are_rejected(string $hash): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new FileChecksumData(ChecksumAlgorithm::Sha256, $hash);
    }
}
