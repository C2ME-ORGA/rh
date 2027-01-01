<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;

final readonly class DocumentMetadataData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(
        public string $documentId,
        public int $versionCount,
        public DocumentVersionData $currentVersion,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public DocumentStatus $status = DocumentStatus::Active,
        public ?DateTimeImmutable $deletedAt = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $documentId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant du document doit être un UUID valide.");
        }

        if ($versionCount < 1) {
            throw new InvalidStorageRequestException('Un document doit compter au moins une version.');
        }

        if ($currentVersion->documentId !== $documentId) {
            throw new InvalidStorageRequestException(
                'La version courante doit appartenir au document décrit.',
            );
        }

        if ($currentVersion->versionNumber !== $versionCount) {
            throw new InvalidStorageRequestException(
                'La version courante doit être la dernière version créée et correspondre au nombre de versions du document.',
            );
        }

        if ($updatedAt < $createdAt) {
            throw new InvalidStorageRequestException(
                'La date de mise à jour ne peut pas précéder la date de création.',
            );
        }

        if ($currentVersion->createdAt < $createdAt) {
            throw new InvalidStorageRequestException(
                'La version courante ne peut pas avoir été créée avant le document.',
            );
        }

        if ($currentVersion->createdAt > $updatedAt) {
            throw new InvalidStorageRequestException(
                'La version courante ne peut pas avoir été créée après la dernière mise à jour du document.',
            );
        }

        if ($status === DocumentStatus::Active && $deletedAt !== null) {
            throw new InvalidStorageRequestException(
                'Un document actif ne peut pas porter de date de suppression logique.',
            );
        }

        if ($status === DocumentStatus::LogicallyDeleted && $deletedAt === null) {
            throw new InvalidStorageRequestException(
                'Un document supprimé logiquement doit porter sa date de suppression.',
            );
        }

        if ($deletedAt !== null) {
            if ($deletedAt < $createdAt) {
                throw new InvalidStorageRequestException(
                    'La date de suppression logique ne peut pas précéder la date de création du document.',
                );
            }

            if ($deletedAt < $currentVersion->createdAt) {
                throw new InvalidStorageRequestException(
                    'La date de suppression logique ne peut pas précéder la création de la dernière version.',
                );
            }

            if ($deletedAt > $updatedAt) {
                throw new InvalidStorageRequestException(
                    'La date de suppression logique ne peut pas être postérieure à la date de mise à jour.',
                );
            }
        }
    }

    public function isDeleted(): bool
    {
        return $this->status === DocumentStatus::LogicallyDeleted;
    }
}
