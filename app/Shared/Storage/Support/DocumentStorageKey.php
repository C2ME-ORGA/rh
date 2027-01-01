<?php

namespace App\Shared\Storage\Support;

use App\Shared\Storage\Exceptions\StorageOperationException;

/**
 * Construction et validation des clés internes opaques du stockage privé.
 *
 * Aucune entrée utilisateur (nom de fichier, type MIME, contenu) n'entre dans
 * la composition d'une clé. Seuls des UUID générés et une extension fixe sont
 * utilisés.
 */
final class DocumentStorageKey
{
    private const string UUID_PATTERN = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    private const string KEY_PATTERN = '#^documents/'.self::UUID_PATTERN.'/'.self::UUID_PATTERN.'\.blob$#D';

    public static function forVersion(string $documentId, string $versionId): string
    {
        $normalizedDocumentId = strtolower($documentId);
        $normalizedVersionId = strtolower($versionId);

        if (
            preg_match('#^'.self::UUID_PATTERN.'$#D', $normalizedDocumentId) !== 1
            || preg_match('#^'.self::UUID_PATTERN.'$#D', $normalizedVersionId) !== 1
        ) {
            throw new StorageOperationException('Identifiant interne de stockage invalide.');
        }

        return sprintf('documents/%s/%s.blob', $normalizedDocumentId, $normalizedVersionId);
    }

    public static function assertValid(string $key): void
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new StorageOperationException('Référence interne de stockage invalide.');
        }
    }
}
