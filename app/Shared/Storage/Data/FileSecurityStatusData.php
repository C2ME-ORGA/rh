<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;

final readonly class FileSecurityStatusData
{
    public function __construct(
        public FileSecurityStatus $status,
        public ?DateTimeImmutable $checkedAt = null,
    ) {
        $requiresCheckTimestamp = match ($status) {
            FileSecurityStatus::NotScanned, FileSecurityStatus::Pending => false,
            FileSecurityStatus::Clean, FileSecurityStatus::Rejected, FileSecurityStatus::Error => true,
        };

        if ($requiresCheckTimestamp && $checkedAt === null) {
            throw new InvalidStorageRequestException(
                'Un résultat effectif de contrôle de sécurité doit porter sa date de contrôle.',
            );
        }

        if (! $requiresCheckTimestamp && $checkedAt !== null) {
            throw new InvalidStorageRequestException(
                'Un fichier non contrôlé ou en attente ne peut pas porter de date de contrôle effectif.',
            );
        }
    }
}
