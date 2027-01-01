<?php

namespace App\Shared\Storage\Support;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use App\Shared\Storage\Exceptions\StorageUnavailableException;

final class StorageConfiguration
{
    public const int DEFAULT_MAX_FILE_SIZE_BYTES = 10 * 1024 * 1024;

    public function maxFileSizeBytes(): int
    {
        $configured = config('storage.documents.max_file_size_bytes');

        if (! is_int($configured) || $configured < 1) {
            throw new StorageUnavailableException;
        }

        return $configured;
    }

    public function assertAcceptableSize(int $sizeBytes): void
    {
        if ($sizeBytes < 1) {
            throw new InvalidStorageRequestException('Le contenu du document ne peut pas être vide.');
        }

        if ($sizeBytes > $this->maxFileSizeBytes()) {
            throw new InvalidStorageRequestException(
                'Le document dépasse la taille maximale autorisée.',
            );
        }
    }
}
