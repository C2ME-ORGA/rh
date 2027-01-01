<?php

namespace App\Shared\Storage\Data;

use App\Shared\Storage\Exceptions\InvalidStorageRequestException;

final readonly class DocumentVersionsData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /**
     * Versions ordonnées par numéro croissant, consécutif à partir de 1.
     *
     * @var list<DocumentVersionData>
     */
    public array $versions;

    /**
     * @param  array<array-key, mixed>  $versions
     */
    public function __construct(
        public string $documentId,
        array $versions,
    ) {
        if (preg_match(self::UUID_PATTERN, $documentId) !== 1) {
            throw new InvalidStorageRequestException("L'identifiant du document doit être un UUID valide.");
        }

        if ($versions === [] || ! array_is_list($versions)) {
            throw new InvalidStorageRequestException('Un document doit présenter au moins une version.');
        }

        $validatedVersions = [];
        $seenVersionNumbers = [];
        $seenVersionIds = [];
        $expectedVersionNumber = 1;

        foreach ($versions as $version) {
            if (! $version instanceof DocumentVersionData) {
                throw new InvalidStorageRequestException(
                    'Chaque version doit être une DocumentVersionData valide.',
                );
            }

            if ($version->documentId !== $documentId) {
                throw new InvalidStorageRequestException(
                    'Chaque version doit appartenir au document demandé.',
                );
            }

            if (isset($seenVersionNumbers[$version->versionNumber])) {
                throw new InvalidStorageRequestException(
                    'Un même numéro de version ne peut pas apparaître plusieurs fois.',
                );
            }

            if (isset($seenVersionIds[$version->versionId])) {
                throw new InvalidStorageRequestException(
                    'Un même identifiant de version ne peut pas apparaître plusieurs fois.',
                );
            }

            if ($version->versionNumber !== $expectedVersionNumber) {
                throw new InvalidStorageRequestException(
                    'Les versions doivent être fournies par numéro croissant et consécutif à partir de 1.',
                );
            }

            $seenVersionNumbers[$version->versionNumber] = true;
            $seenVersionIds[$version->versionId] = true;
            $validatedVersions[] = $version;
            $expectedVersionNumber++;
        }

        $this->versions = $validatedVersions;
    }
}
