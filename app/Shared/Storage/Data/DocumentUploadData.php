<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

final readonly class DocumentUploadData
{
    public const int MAX_FILE_NAME_LENGTH = 255;

    public const int MAX_MIME_TYPE_LENGTH = 127;

    private const string MIME_TYPE_PATTERN = '/^[a-z0-9][a-z0-9!#$&^_.+-]*\/[a-z0-9][a-z0-9!#$&^_.+-]*$/D';

    public function __construct(
        public string $fileName,
        public string $mimeType,
        public string $contents,
    ) {
        self::assertFileName($fileName);
        self::assertMimeType($mimeType);

        if ($contents === '') {
            throw new InvalidStorageRequestException('Le contenu du fichier ne peut pas être vide.');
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

        if (mb_strlen($fileName) > self::MAX_FILE_NAME_LENGTH) {
            throw new InvalidStorageRequestException(
                'Le nom du fichier ne peut pas dépasser '.self::MAX_FILE_NAME_LENGTH.' caractères.',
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
            strlen($mimeType) > self::MAX_MIME_TYPE_LENGTH
            || preg_match(self::MIME_TYPE_PATTERN, $mimeType) !== 1
        ) {
            throw new InvalidStorageRequestException(
                'Le type MIME doit être un type valide en minuscules, sans paramètres.',
            );
        }
    }
}
