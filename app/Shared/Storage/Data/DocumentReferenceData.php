<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

final readonly class DocumentReferenceData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        public string $documentId,
        public ?int $versionNumber = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $documentId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant du document doit être un UUID valide.");
        }

        if ($versionNumber !== null && $versionNumber < 1) {
            throw new InvalidStorageRequestException(
                'Le numéro de version doit être un entier positif ou être omis pour la version courante.',
            );
        }
    }
}
