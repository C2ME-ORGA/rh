<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

final readonly class DocumentIdentifierData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        public string $documentId,
    ) {
        if (preg_match(self::UUID_PATTERN, $documentId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant du document doit être un UUID valide.");
        }
    }
}
