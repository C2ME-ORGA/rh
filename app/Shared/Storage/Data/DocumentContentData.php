<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

final readonly class DocumentContentData
{
    public function __construct(
        public DocumentVersionData $version,
        public string $contents,
    ) {
        if ($contents === '') {
            throw new InvalidStorageRequestException('Le contenu du document ne peut pas être vide.');
        }

        if (strlen($contents) !== $version->sizeBytes) {
            throw new InvalidStorageRequestException(
                'La taille du contenu ne correspond pas aux métadonnées de la version.',
            );
        }

        $computedHash = hash($version->checksum->algorithm->value, $contents);

        if (! hash_equals($version->checksum->hash, $computedHash)) {
            throw new InvalidStorageRequestException(
                "L'empreinte du contenu ne correspond pas aux métadonnées de la version.",
            );
        }
    }
}
