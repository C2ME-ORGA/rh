<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;

final readonly class DocumentVersionData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    private const string MIME_TYPE_PATTERN = '/^[a-z0-9][a-z0-9!#$&^_.+-]*\/[a-z0-9][a-z0-9!#$&^_.+-]*$/D';

    public function __construct(
        public string $versionId,
        public string $documentId,
        public int $versionNumber,
        public string $fileName,
        public string $mimeType,
        public int $sizeBytes,
        public FileChecksumData $checksum,
        public FileSecurityStatusData $securityStatus,
        public DateTimeImmutable $createdAt,
    ) {
        if (preg_match(self::UUID_PATTERN, $versionId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant de version doit être un UUID valide.");
        }

        if (preg_match(self::UUID_PATTERN, $documentId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant du document doit être un UUID valide.");
        }

        if ($versionNumber < 1) {
            throw new InvalidStorageRequestException('Le numéro de version doit être un entier positif.');
        }

        self::assertFileName($fileName);
        self::assertMimeType($mimeType);

        if ($sizeBytes < 1) {
            throw new InvalidStorageRequestException('La taille du fichier doit être strictement positive.');
        }
    }

    private static function assertFileName(string $fileName): void
    {
        if (preg_match('//u', $fileName) !== 1) {
            throw new InvalidStorageRequestException('Le nom du fichier doit être un texte UTF-8 valide.');
        }

        if (trim($fileName) === '' || trim($fileName) !== $fileName) {
            throw new InvalidStorageRequestException(
                'Le nom du fichier ne peut pas être vide ni commencer ou finir par un espace.',
            );
        }

        if (mb_strlen($fileName) > DocumentUploadData::MAX_FILE_NAME_LENGTH) {
            throw new InvalidStorageRequestException(
                'Le nom du fichier ne peut pas dépasser '.DocumentUploadData::MAX_FILE_NAME_LENGTH.' caractères.',
            );
        }

        if ($fileName === '.' || $fileName === '..') {
            throw new InvalidStorageRequestException('Le nom du fichier est invalide.');
        }

        if (
            str_contains($fileName, '/')
            || str_contains($fileName, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $fileName) === 1
        ) {
            throw new InvalidStorageRequestException(
                'Le nom du fichier ne doit pas contenir de séparateur de chemin ni de caractère de contrôle.',
            );
        }
    }

    private static function assertMimeType(string $mimeType): void
    {
        if (
            strlen($mimeType) > DocumentUploadData::MAX_MIME_TYPE_LENGTH
            || preg_match(self::MIME_TYPE_PATTERN, $mimeType) !== 1
        ) {
            throw new InvalidStorageRequestException(
                'Le type MIME doit être un type valide en minuscules, sans paramètres.',
            );
        }
    }
}
