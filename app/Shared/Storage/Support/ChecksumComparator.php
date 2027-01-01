<?php

namespace App\Shared\Storage\Support;

use App\Shared\Storage\Enums\IntegrityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

/**
 * Comparaisons internes d'empreintes cryptographiques en temps constant.
 */
final class ChecksumComparator
{
    public static function assertSameAlgorithm(string $expectedAlgorithm, string $actualAlgorithm): void
    {
        if (! hash_equals($expectedAlgorithm, $actualAlgorithm)) {
            throw new InvalidStorageRequestException(
                'Les empreintes attendue et calculée doivent utiliser le même algorithme.',
            );
        }
    }

    public static function statusFor(string $expectedHash, string $actualHash): IntegrityStatus
    {
        return hash_equals($expectedHash, $actualHash)
            ? IntegrityStatus::Valid
            : IntegrityStatus::Mismatch;
    }
}
