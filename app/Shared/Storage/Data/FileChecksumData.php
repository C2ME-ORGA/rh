<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

final readonly class FileChecksumData
{
    public function __construct(
        public ChecksumAlgorithm $algorithm,
        public string $hash,
    ) {
        $expectedLength = $algorithm->hexLength();

        if (
            strlen($hash) !== $expectedLength
            || preg_match('/^[0-9a-f]{'.$expectedLength.'}$/D', $hash) !== 1
        ) {
            throw new InvalidStorageRequestException(
                "L'empreinte du fichier doit être une chaîne hexadécimale minuscule adaptée à l'algorithme.",
            );
        }
    }
}
