<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Enums\IntegrityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use App\Shared\Storage\Support\ChecksumComparator;
use DateTimeImmutable;

final readonly class IntegrityCheckData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        public string $documentId,
        public int $versionNumber,
        public FileChecksumData $expectedChecksum,
        public FileChecksumData $actualChecksum,
        public IntegrityStatus $status,
        public DateTimeImmutable $checkedAt,
    ) {
        if (preg_match(self::UUID_PATTERN, $documentId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant du document doit être un UUID valide.");
        }

        if ($versionNumber < 1) {
            throw new InvalidStorageRequestException('Le numéro de version doit être un entier positif.');
        }

        ChecksumComparator::assertSameAlgorithm(
            $expectedChecksum->algorithm->value,
            $actualChecksum->algorithm->value,
        );

        $expectedStatus = ChecksumComparator::statusFor(
            $expectedChecksum->hash,
            $actualChecksum->hash,
        );

        if ($status !== $expectedStatus) {
            throw new InvalidStorageRequestException(
                "Le statut d'intégrité doit correspondre à la comparaison des empreintes.",
            );
        }
    }
}
