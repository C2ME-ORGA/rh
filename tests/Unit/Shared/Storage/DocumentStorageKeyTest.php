<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Support\DocumentStorageKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DocumentStorageKeyTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    private const string VERSION_ID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    public function test_key_is_deterministic_and_built_only_from_opaque_identifiers(): void
    {
        $expected = 'documents/'.self::DOCUMENT_ID.'/'.self::VERSION_ID.'.blob';

        $this->assertSame(
            $expected,
            DocumentStorageKey::forVersion(self::DOCUMENT_ID, self::VERSION_ID),
        );
        $this->assertSame(
            $expected,
            DocumentStorageKey::forVersion(strtoupper(self::DOCUMENT_ID), strtoupper(self::VERSION_ID)),
        );

        DocumentStorageKey::assertValid($expected);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKeys(): array
    {
        return [
            'vide' => [''],
            'chemin absolu' => ['/documents/'.self::DOCUMENT_ID.'/'.self::VERSION_ID.'.blob'],
            'traversee' => ['documents/../'.self::VERSION_ID.'.blob'],
            'nom utilisateur' => ['documents/'.self::DOCUMENT_ID.'/contrat.pdf'],
            'sans prefixe' => [self::DOCUMENT_ID.'/'.self::VERSION_ID.'.blob'],
            'extension differente' => ['documents/'.self::DOCUMENT_ID.'/'.self::VERSION_ID.'.pdf'],
            'uuid invalide' => ['documents/invalide/'.self::VERSION_ID.'.blob'],
            'segment supplementaire' => ['documents/'.self::DOCUMENT_ID.'/'.self::VERSION_ID.'/x.blob'],
        ];
    }

    #[DataProvider('invalidKeys')]
    public function test_invalid_internal_keys_are_rejected(string $key): void
    {
        $this->expectException(StorageOperationException::class);

        DocumentStorageKey::assertValid($key);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidIdentifiers(): array
    {
        return [
            'document invalide' => ['invalide', self::VERSION_ID],
            'version invalide' => [self::DOCUMENT_ID, '../contrat'],
            'identifiant avec separateur' => [self::DOCUMENT_ID.'/', self::VERSION_ID],
            'identifiant vide' => ['', self::VERSION_ID],
        ];
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_identifiers_cannot_build_a_key(string $documentId, string $versionId): void
    {
        $this->expectException(StorageOperationException::class);

        DocumentStorageKey::forVersion($documentId, $versionId);
    }
}
