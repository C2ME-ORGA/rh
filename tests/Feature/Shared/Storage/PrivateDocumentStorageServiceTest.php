<?php

namespace Tests\Feature\Shared\Storage;

use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Enums\ChecksumAlgorithm;
use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Enums\IntegrityStatus;
use App\Shared\Storage\Exceptions\DocumentDeletedException;
use App\Shared\Storage\Exceptions\DocumentNotFoundException;
use App\Shared\Storage\Exceptions\DocumentVersionNotFoundException;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Exceptions\StorageUnavailableException;
use App\Shared\Storage\Security\FileSecurityScanner;
use App\Shared\Storage\Support\DocumentIdentifierGenerator;
use Illuminate\Support\Facades\DB;

class PrivateDocumentStorageServiceTest extends StorageServiceTestCase
{
    public function test_store_persists_private_file_metadata_version_and_content(): void
    {
        $contents = "%PDF-1.4\x00\xFF\xFE contenu binaire\n";
        $metadata = $this->storage()->store(new DocumentUploadData(
            'contrat confidentiel.pdf',
            'application/pdf',
            $contents,
        ));

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $metadata->documentId);
        $this->assertSame(1, $metadata->versionCount);
        $this->assertSame(DocumentStatus::Active, $metadata->status);
        $this->assertNull($metadata->deletedAt);
        $this->assertFalse($metadata->isDeleted());
        $this->assertSame(1, $metadata->currentVersion->versionNumber);
        $this->assertSame($metadata->documentId, $metadata->currentVersion->documentId);
        $this->assertSame('contrat confidentiel.pdf', $metadata->currentVersion->fileName);
        $this->assertSame('application/pdf', $metadata->currentVersion->mimeType);
        $this->assertSame(strlen($contents), $metadata->currentVersion->sizeBytes);
        $this->assertSame(ChecksumAlgorithm::Sha256, $metadata->currentVersion->checksum->algorithm);
        $this->assertSame(hash('sha256', $contents), $metadata->currentVersion->checksum->hash);
        $this->assertSame(FileSecurityStatus::NotScanned, $metadata->currentVersion->securityStatus->status);
        $this->assertNull($metadata->currentVersion->securityStatus->checkedAt);

        $this->assertDatabaseCount('storage_documents', 1);
        $this->assertDatabaseCount('storage_document_versions', 1);

        $storageKey = $this->storedStorageKey($metadata->documentId);
        $this->assertMatchesRegularExpression(
            '#^documents/[0-9a-f-]{36}/[0-9a-f-]{36}\.blob$#',
            $storageKey,
        );
        $this->assertStringNotContainsString('contrat', $storageKey);

        $realDisk = $this->app->make('filesystem')->disk('local');
        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame($contents, $realDisk->get($storageKey));
        $this->assertSame(strlen($contents), $realDisk->size($storageKey));
        $this->assertSame(1, $this->privateDiskRootFileCount());
        $this->assertPublicStorageIsEmpty();

        $this->assertNoInternalDetailsExposed($metadata, [
            $storageKey,
            $this->storageRoot,
            str_replace('\\', '/', $this->storageRoot),
            'storage_key',
            'documents/',
        ]);

        $read = $this->storage()->read($this->reference($metadata->documentId));
        $this->assertSame($contents, $read->contents);
        $this->assertEquals($metadata->currentVersion, $read->version);

        $metadataReloaded = $this->storage()->metadata($this->identifier($metadata->documentId));
        $this->assertEquals($metadata, $metadataReloaded);

        $integrity = $this->storage()->verifyIntegrity($this->reference($metadata->documentId));
        $this->assertSame(IntegrityStatus::Valid, $integrity->status);
        $this->assertSame($metadata->currentVersion->checksum->hash, $integrity->expectedChecksum->hash);
        $this->assertSame($integrity->expectedChecksum->hash, $integrity->actualChecksum->hash);

        $security = $this->storage()->securityStatus($this->reference($metadata->documentId));
        $this->assertSame(FileSecurityStatus::NotScanned, $security->status);
        $this->assertNull($security->checkedAt);
        $this->assertFalse($this->app->bound(FileSecurityScanner::class));
    }

    public function test_delete_is_logical_idempotent_and_never_deletes_physical_file(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu initial'));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');
        $beforeVersion = DB::table('storage_document_versions')->first();
        $this->assertNotNull($beforeVersion);

        $this->storage()->delete($this->identifier($metadata->documentId));

        $deleted = $this->storage()->metadata($this->identifier($metadata->documentId));
        $this->assertSame(DocumentStatus::LogicallyDeleted, $deleted->status);
        $this->assertTrue($deleted->isDeleted());
        $this->assertNotNull($deleted->deletedAt);
        $this->assertEquals($deleted->deletedAt, $deleted->updatedAt);
        $this->assertEquals($metadata->createdAt, $deleted->createdAt);
        $this->assertEquals($metadata->currentVersion, $deleted->currentVersion);
        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame('contenu initial', $realDisk->get($storageKey));
        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertEquals($beforeVersion, DB::table('storage_document_versions')->first());

        $this->storage()->delete($this->identifier($metadata->documentId));

        $afterSecondDelete = $this->storage()->metadata($this->identifier($metadata->documentId));
        $this->assertEquals($deleted->deletedAt, $afterSecondDelete->deletedAt);
        $this->assertEquals($deleted->updatedAt, $afterSecondDelete->updatedAt);
        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame(1, $this->privateDiskRootFileCount());
        $this->assertPublicStorageIsEmpty();
    }

    public function test_read_and_replace_refuse_deleted_document_while_technical_queries_remain_available(): void
    {
        $metadata = $this->storage()->store($this->upload('version un'));
        $this->storage()->replace($this->replaceRequest($metadata->documentId, 'version deux'));
        $this->storage()->delete($this->identifier($metadata->documentId));

        foreach ([
            fn () => $this->storage()->read($this->reference($metadata->documentId)),
            fn () => $this->storage()->read($this->reference($metadata->documentId, 1)),
        ] as $operation) {
            try {
                $operation();
                $this->fail('La lecture d’un document supprimé doit être refusée.');
            } catch (DocumentDeletedException $exception) {
                $this->assertSame('Document supprimé logiquement.', $exception->getMessage());
            }
        }

        try {
            $this->storage()->replace($this->replaceRequest($metadata->documentId, 'version trois'));
            $this->fail('Le remplacement d’un document supprimé doit être refusé.');
        } catch (DocumentDeletedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseCount('storage_document_versions', 2);
        $this->assertSame(2, $this->privateDiskRootFileCount());

        $versions = $this->storage()->versions($this->identifier($metadata->documentId));
        $this->assertSame([1, 2], array_map(
            static fn ($version): int => $version->versionNumber,
            $versions->versions,
        ));

        $integrity = $this->storage()->verifyIntegrity($this->reference($metadata->documentId, 1));
        $this->assertSame(IntegrityStatus::Valid, $integrity->status);

        $security = $this->storage()->securityStatus($this->reference($metadata->documentId, 2));
        $this->assertSame(FileSecurityStatus::NotScanned, $security->status);

        $metadataDeleted = $this->storage()->metadata($this->identifier($metadata->documentId));
        $this->assertSame(DocumentStatus::LogicallyDeleted, $metadataDeleted->status);
    }

    public function test_replace_creates_contiguous_versions_preserves_history_and_allows_reading_old_versions(): void
    {
        $metadataV1 = $this->storage()->store($this->upload('contenu version 1', 'initial.pdf'));
        $v1Key = $this->storedStorageKey($metadataV1->documentId, 1);

        $metadataV2 = $this->storage()->replace($this->replaceRequest(
            $metadataV1->documentId,
            'contenu version 2 plus long',
            'avenant-2.txt',
            'text/plain',
        ));

        $this->assertSame(2, $metadataV2->versionCount);
        $this->assertSame(2, $metadataV2->currentVersion->versionNumber);
        $this->assertSame('avenant-2.txt', $metadataV2->currentVersion->fileName);
        $this->assertSame('text/plain', $metadataV2->currentVersion->mimeType);
        $this->assertSame(strlen('contenu version 2 plus long'), $metadataV2->currentVersion->sizeBytes);
        $this->assertSame(hash('sha256', 'contenu version 2 plus long'), $metadataV2->currentVersion->checksum->hash);
        $this->assertSame(DocumentStatus::Active, $metadataV2->status);
        $this->assertNotSame($metadataV1->currentVersion->versionId, $metadataV2->currentVersion->versionId);

        $metadataV3 = $this->storage()->replace($this->replaceRequest(
            $metadataV1->documentId,
            'contenu version 3',
            'avenant-3.txt',
            'text/plain',
        ));

        $this->assertSame(3, $metadataV3->versionCount);
        $this->assertSame(3, $metadataV3->currentVersion->versionNumber);
        $this->assertDatabaseCount('storage_documents', 1);
        $this->assertDatabaseCount('storage_document_versions', 3);
        $this->assertSame(3, $this->privateDiskRootFileCount());

        $versions = $this->storage()->versions($this->identifier($metadataV1->documentId));
        $this->assertSame([1, 2, 3], array_map(
            static fn ($version): int => $version->versionNumber,
            $versions->versions,
        ));
        $this->assertSame(
            [
                'contenu version 1',
                'contenu version 2 plus long',
                'contenu version 3',
            ],
            [
                $this->storage()->read($this->reference($metadataV1->documentId, 1))->contents,
                $this->storage()->read($this->reference($metadataV1->documentId, 2))->contents,
                $this->storage()->read($this->reference($metadataV1->documentId, 3))->contents,
            ],
        );
        $this->assertSame(
            $this->storage()->read($this->reference($metadataV1->documentId))->contents,
            'contenu version 3',
        );

        $realDisk = $this->app->make('filesystem')->disk('local');
        $this->assertSame('contenu version 1', $realDisk->get($v1Key));
        $this->assertSame('initial.pdf', $versions->versions[0]->fileName);
        $this->assertSame(hash('sha256', 'contenu version 1'), $versions->versions[0]->checksum->hash);
        $this->assertSame(
            DB::table('storage_documents')->where('id', $metadataV1->documentId)->value('current_version_id'),
            $metadataV3->currentVersion->versionId,
        );
        $this->assertSame(
            3,
            (int) DB::table('storage_documents')->where('id', $metadataV1->documentId)->value('version_count'),
        );
    }

    public function test_verify_integrity_detects_corruption_without_modifying_metadata_and_read_refuses_missing_or_corrupted_file(): void
    {
        $contents = 'contenu original';
        $metadata = $this->storage()->store($this->upload($contents));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');

        $realDisk->put($storageKey, 'contenu altéré', ['visibility' => 'private']);

        $integrity = $this->storage()->verifyIntegrity($this->reference($metadata->documentId));
        $this->assertSame(IntegrityStatus::Mismatch, $integrity->status);
        $this->assertSame(hash('sha256', $contents), $integrity->expectedChecksum->hash);
        $this->assertSame(hash('sha256', 'contenu altéré'), $integrity->actualChecksum->hash);

        $metadataAfter = $this->storage()->metadata($this->identifier($metadata->documentId));
        $this->assertEquals($metadata, $metadataAfter);
        $this->assertDatabaseCount('storage_document_versions', 1);

        try {
            $this->storage()->read($this->reference($metadata->documentId));
            $this->fail('La lecture d’un fichier altéré doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le contenu stocké du document est incohérent.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString($storageKey, $exception->getMessage());
            $this->assertStringNotContainsString($this->storageRoot, $exception->getMessage());
        }

        $realDisk->delete($storageKey);

        foreach ([
            fn () => $this->storage()->verifyIntegrity($this->reference($metadata->documentId)),
            fn () => $this->storage()->read($this->reference($metadata->documentId)),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Un fichier physique manquant doit échouer.');
            } catch (StorageOperationException $exception) {
                $this->assertSame('Le fichier stocké est introuvable ou illisible.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }

        $metadataStillAvailable = $this->storage()->metadata($this->identifier($metadata->documentId));
        $this->assertEquals($metadata, $metadataStillAvailable);
        $this->assertCount(1, $this->storage()->versions($this->identifier($metadata->documentId))->versions);
    }

    public function test_missing_documents_and_versions_raise_contractual_exceptions(): void
    {
        $unknownId = '00000000-0000-4000-8000-000000000000';
        $metadata = $this->storage()->store($this->upload());

        foreach ([
            fn () => $this->storage()->metadata($this->identifier($unknownId)),
            fn () => $this->storage()->read($this->reference($unknownId)),
            fn () => $this->storage()->delete($this->identifier($unknownId)),
            fn () => $this->storage()->versions($this->identifier($unknownId)),
            fn () => $this->storage()->verifyIntegrity($this->reference($unknownId)),
            fn () => $this->storage()->securityStatus($this->reference($unknownId)),
            fn () => $this->storage()->replace($this->replaceRequest($unknownId, 'nouveau')),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Un document inexistant doit lever DocumentNotFoundException.');
            } catch (DocumentNotFoundException $exception) {
                $this->assertSame('Document introuvable.', $exception->getMessage());
            }
        }

        foreach ([
            fn () => $this->storage()->read($this->reference($metadata->documentId, 99)),
            fn () => $this->storage()->verifyIntegrity($this->reference($metadata->documentId, 99)),
            fn () => $this->storage()->securityStatus($this->reference($metadata->documentId, 99)),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Une version inexistante doit lever DocumentVersionNotFoundException.');
            } catch (DocumentVersionNotFoundException $exception) {
                $this->assertSame('Version du document introuvable.', $exception->getMessage());
            }
        }
    }

    public function test_size_limit_is_checked_before_any_write_or_persistence(): void
    {
        config()->set('storage.documents.max_file_size_bytes', 4);

        try {
            $this->storage()->store($this->upload('12345'));
            $this->fail('Un document trop volumineux doit être refusé.');
        } catch (InvalidStorageRequestException $exception) {
            $this->assertSame('Le document dépasse la taille maximale autorisée.', $exception->getMessage());
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertDatabaseCount('storage_document_versions', 0);
        $this->assertSame(0, $this->privateDiskRootFileCount());
        $this->assertPublicStorageIsEmpty();

        $stored = $this->storage()->store($this->upload('1234'));
        $this->assertSame(4, $stored->currentVersion->sizeBytes);
    }

    public function test_unsafe_or_incomplete_local_disk_configuration_is_unavailable_without_side_effect(): void
    {
        $configurations = [
            'driver distant' => ['filesystems.disks.local.driver' => 's3'],
            'racine publique storage' => ['filesystems.disks.local.root' => storage_path('app/public')],
            'racine publique public_path' => ['filesystems.disks.local.root' => public_path()],
            'visibilite publique' => ['filesystems.disks.local.visibility' => 'public'],
            'repertoire public' => ['filesystems.disks.local.directory_visibility' => 'public'],
            'racine vide' => ['filesystems.disks.local.root' => ''],
            'racine avec traversee' => [
                'filesystems.disks.local.root' => $this->storageRoot.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'public',
            ],
            'liens symboliques autorises' => ['filesystems.disks.local.links' => 'skip'],
        ];

        foreach ($configurations as $label => $override) {
            config()->set([
                'filesystems.disks.local.driver' => 'local',
                'filesystems.disks.local.root' => $this->storageRoot,
                'filesystems.disks.local.visibility' => null,
                'filesystems.disks.local.directory_visibility' => null,
                'filesystems.disks.local.links' => null,
                ...$override,
            ]);
            $this->app->make('filesystem')->forgetDisk('local');

            try {
                $this->storage()->store($this->upload());
                $this->fail("La configuration {$label} doit être refusée.");
            } catch (StorageUnavailableException $exception) {
                $this->assertSame(
                    'Le service de stockage documentaire est indisponible.',
                    $exception->getMessage(),
                );
            }
        }

        config()->set('filesystems.disks.local.driver', 'local');
        config()->set('filesystems.disks.local.root', $this->storageRoot);
        config()->set('filesystems.disks.local.links', null);
        config()->set('storage.documents.max_file_size_bytes', 0);

        try {
            $this->storage()->store($this->upload());
            $this->fail('Une limite de taille invalide doit être refusée.');
        } catch (StorageUnavailableException) {
            $this->addToAssertionCount(1);
        }

        config()->set('filesystems.disks.local', null);

        try {
            $this->storage()->metadata($this->identifier('00000000-0000-4000-8000-000000000000'));
            $this->fail('Un disque local absent doit être signalé indisponible.');
        } catch (StorageUnavailableException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertSame(0, $this->privateDiskRootFileCount());
        $this->assertPublicStorageIsEmpty();
    }

    public function test_uppercase_identifiers_are_normalized_for_lookup(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu'));

        $uppercase = strtoupper($metadata->documentId);
        $resolved = $this->storage()->metadata(new DocumentIdentifierData($uppercase));
        $this->assertSame($metadata->documentId, $resolved->documentId);
        $this->assertSame('contenu', $this->storage()->read(new DocumentReferenceData($uppercase))->contents);
    }

    public function test_security_status_returns_persisted_state_without_inventing_clean(): void
    {
        $metadata = $this->storage()->store($this->upload());
        $this->assertSame(
            FileSecurityStatus::NotScanned,
            $this->storage()->securityStatus($this->reference($metadata->documentId))->status,
        );

        $checkedAt = '2027-01-01 12:00:00';
        DB::table('storage_document_versions')
            ->where('document_id', $metadata->documentId)
            ->update([
                'security_status' => FileSecurityStatus::Clean->value,
                'security_checked_at' => $checkedAt,
            ]);

        $status = $this->storage()->securityStatus($this->reference($metadata->documentId));
        $this->assertSame(FileSecurityStatus::Clean, $status->status);
        $this->assertNotNull($status->checkedAt);
        $this->assertSame($checkedAt, $status->checkedAt->format('Y-m-d H:i:s'));
    }

    public function test_stored_document_is_never_written_to_public_disk_and_public_responses_do_not_leak_internal_details(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu un'));
        $metadata = $this->storage()->replace($this->replaceRequest($metadata->documentId, 'contenu deux'));

        $keys = $this->storedStorageKeys($metadata->documentId);
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1]);

        $forbidden = [
            ...$keys,
            $this->storageRoot,
            str_replace('\\', '/', $this->storageRoot),
            'storage_key',
            'documents/',
            '.blob',
        ];

        $responses = [
            $metadata,
            $this->storage()->metadata($this->identifier($metadata->documentId)),
            $this->storage()->versions($this->identifier($metadata->documentId)),
            $this->storage()->read($this->reference($metadata->documentId)),
            $this->storage()->verifyIntegrity($this->reference($metadata->documentId)),
            $this->storage()->securityStatus($this->reference($metadata->documentId)),
        ];

        foreach ($responses as $response) {
            $this->assertNoInternalDetailsExposed($response, $forbidden);
        }

        $this->assertPublicStorageIsEmpty();
        $this->assertSame(2, $this->privateDiskRootFileCount());
        $this->assertStringStartsWith(
            str_replace('\\', '/', $this->storageRoot).'/documents/',
            str_replace('\\', '/', $this->app->make('filesystem')->disk('local')->path($keys[0])),
        );
    }

    public function test_identifier_collision_is_rejected_without_overwriting_existing_document_or_file(): void
    {
        $documentId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $versionIdOne = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $versionIdTwo = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

        $generator = new class($documentId, $versionIdOne, $versionIdTwo) implements DocumentIdentifierGenerator
        {
            private int $documentCalls = 0;

            private int $versionCalls = 0;

            public function __construct(
                private readonly string $documentId,
                private readonly string $firstVersionId,
                private readonly string $secondVersionId,
            ) {}

            public function newDocumentId(): string
            {
                $this->documentCalls++;

                return $this->documentId;
            }

            public function newVersionId(): string
            {
                $this->versionCalls++;

                return $this->versionCalls === 1 ? $this->firstVersionId : $this->secondVersionId;
            }
        };

        $this->app->instance(DocumentIdentifierGenerator::class, $generator);
        $service = $this->storage();

        $first = $service->store($this->upload('premier contenu'));
        $firstKey = $this->storedStorageKey($documentId);

        try {
            $service->store($this->upload('second contenu'));
            $this->fail('Une collision d’identifiant document doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le dépôt du document a échoué.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertDatabaseCount('storage_documents', 1);
        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertSame(1, $this->privateDiskRootFileCount());
        $realDisk = $this->app->make('filesystem')->disk('local');
        $this->assertTrue($realDisk->exists($firstKey));
        $this->assertSame('premier contenu', $realDisk->get($firstKey));
        $this->assertEquals($first, $service->metadata($this->identifier($documentId)));
    }

    public function test_identifier_and_file_collision_on_same_version_is_rejected_without_overwrite(): void
    {
        $documentId = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $versionId = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';

        $generator = new class($documentId, $versionId) implements DocumentIdentifierGenerator
        {
            public function __construct(
                private readonly string $documentId,
                private readonly string $versionId,
            ) {}

            public function newDocumentId(): string
            {
                return $this->documentId;
            }

            public function newVersionId(): string
            {
                return $this->versionId;
            }
        };

        $this->app->instance(DocumentIdentifierGenerator::class, $generator);
        $service = $this->storage();

        $service->store($this->upload('contenu original'));
        $storageKey = $this->storedStorageKey($documentId);

        try {
            $service->store($this->upload('contenu écrasant'));
            $this->fail('Une collision de clé de stockage doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Un fichier de stockage existe déjà pour cette version.', $exception->getMessage());
        }

        $this->assertDatabaseCount('storage_documents', 1);
        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertSame('contenu original', $this->app->make('filesystem')->disk('local')->get($storageKey));
        $this->assertSame(1, $this->privateDiskRootFileCount());
    }
}
