<?php

namespace Tests\Feature\Shared\Storage;

use App\Shared\Storage\Enums\DocumentStatus;
use App\Shared\Storage\Exceptions\DocumentDeletedException;
use App\Shared\Storage\Exceptions\DocumentNotFoundException;
use App\Shared\Storage\Exceptions\StorageOperationException;
use Illuminate\Contracts\Filesystem\Filesystem as FilesystemContract;
use Illuminate\Support\Facades\DB;
use Mockery;

class PrivateDocumentStorageFailureTest extends StorageServiceTestCase
{
    public function test_sql_failure_after_store_write_rolls_back_and_removes_orphan_file(): void
    {
        $this->createInsertAbortTrigger('storage_document_versions', 'store_version_abort', 'sql-secret-store');

        try {
            $this->storage()->store($this->upload('contenu'));
            $this->fail('Un échec SQL après écriture doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le dépôt du document a échoué.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sql-secret', $exception->getMessage());
        } finally {
            $this->dropTrigger('store_version_abort');
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertDatabaseCount('storage_document_versions', 0);
        $this->assertSame(0, $this->privateDiskRootFileCount());
        $this->assertPublicStorageIsEmpty();
    }

    public function test_sql_failure_on_document_insert_after_store_write_removes_orphan_file(): void
    {
        $this->createInsertAbortTrigger('storage_documents', 'store_document_abort', 'sql-secret-document');

        try {
            $this->storage()->store($this->upload('contenu'));
            $this->fail('Un échec SQL sur le document doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le dépôt du document a échoué.', $exception->getMessage());
            $this->assertStringNotContainsString('sql-secret-document', $exception->getMessage());
        } finally {
            $this->dropTrigger('store_document_abort');
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertDatabaseCount('storage_document_versions', 0);
        $this->assertSame(0, $this->privateDiskRootFileCount());
    }

    public function test_sql_failure_during_replace_rolls_back_and_removes_only_the_new_file(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu version 1'));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');
        $this->createInsertAbortTrigger('storage_document_versions', 'replace_version_abort', 'sql-secret-replace');

        try {
            $this->storage()->replace($this->replaceRequest($metadata->documentId, 'contenu version 2'));
            $this->fail('Un échec SQL pendant le remplacement doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le remplacement du document a échoué.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sql-secret-replace', $exception->getMessage());
        } finally {
            $this->dropTrigger('replace_version_abort');
        }

        $this->assertDatabaseCount('storage_documents', 1);
        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertSame(1, (int) DB::table('storage_documents')->where('id', $metadata->documentId)->value('version_count'));
        $this->assertSame($metadata->currentVersion->versionId, DB::table('storage_documents')->where('id', $metadata->documentId)->value('current_version_id'));
        $this->assertSame(1, $this->privateDiskRootFileCount());
        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame('contenu version 1', $realDisk->get($storageKey));
        $this->assertEquals($metadata, $this->storage()->metadata($this->identifier($metadata->documentId)));
    }

    public function test_sql_failure_during_replace_update_rolls_back_version_and_compensates_new_file(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu version 1'));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');
        DB::unprepared(
            "CREATE TRIGGER replace_update_abort
            BEFORE UPDATE ON storage_documents
            BEGIN
                SELECT RAISE(ABORT, 'sql-secret-update');
            END;",
        );

        try {
            $this->storage()->replace($this->replaceRequest($metadata->documentId, 'contenu version 2'));
            $this->fail('Un échec SQL de mise à jour doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le remplacement du document a échoué.', $exception->getMessage());
            $this->assertStringNotContainsString('sql-secret-update', $exception->getMessage());
        } finally {
            $this->dropTrigger('replace_update_abort');
        }

        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertSame(1, $this->privateDiskRootFileCount());
        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame('contenu version 1', $realDisk->get($storageKey));
        $this->assertEquals($metadata, $this->storage()->metadata($this->identifier($metadata->documentId)));
    }

    public function test_unique_version_conflict_during_replace_is_compensated_without_gap(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu version 1'));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');
        DB::unprepared(
            "CREATE TRIGGER replace_version_conflict
            BEFORE INSERT ON storage_document_versions
            WHEN NEW.version_number = 2
            BEGIN
                SELECT RAISE(ABORT, 'sql-secret-version-conflict');
            END;",
        );

        try {
            $this->storage()->replace($this->replaceRequest($metadata->documentId, 'contenu version 2'));
            $this->fail('Un conflit de version doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('Le remplacement du document a échoué.', $exception->getMessage());
            $this->assertStringNotContainsString('sql-secret-version-conflict', $exception->getMessage());
        } finally {
            $this->dropTrigger('replace_version_conflict');
        }

        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertSame(1, $this->privateDiskRootFileCount());
        $this->assertSame('contenu version 1', $realDisk->get($storageKey));
        $this->assertEquals($metadata, $this->storage()->metadata($this->identifier($metadata->documentId)));
    }

    public function test_replace_refuses_deleted_document_without_writing_new_file(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu version 1'));
        $this->storage()->delete($this->identifier($metadata->documentId));

        try {
            $this->storage()->replace($this->replaceRequest($metadata->documentId, 'contenu version 2'));
            $this->fail('Un document supprimé doit être refusé au remplacement.');
        } catch (DocumentDeletedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $this->privateDiskRootFileCount());
        $this->assertDatabaseCount('storage_document_versions', 1);
    }

    public function test_replace_refuses_unknown_document_without_writing_new_file(): void
    {
        try {
            $this->storage()->replace($this->replaceRequest(
                '00000000-0000-4000-8000-000000000000',
                'contenu version 2',
            ));
            $this->fail('Un document inconnu doit être refusé au remplacement.');
        } catch (DocumentNotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->privateDiskRootFileCount());
        $this->assertDatabaseCount('storage_documents', 0);
    }

    public function test_sql_failure_during_delete_rolls_back_without_physical_change(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu'));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');
        DB::unprepared(
            "CREATE TRIGGER delete_update_abort
            BEFORE UPDATE ON storage_documents
            BEGIN
                SELECT RAISE(ABORT, 'sql-secret-delete');
            END;",
        );

        try {
            $this->storage()->delete($this->identifier($metadata->documentId));
            $this->fail('Un échec SQL de suppression logique doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame('La suppression logique du document a échoué.', $exception->getMessage());
            $this->assertStringNotContainsString('sql-secret-delete', $exception->getMessage());
        } finally {
            $this->dropTrigger('delete_update_abort');
        }

        $this->assertEquals($metadata, $this->storage()->metadata($this->identifier($metadata->documentId)));
        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame('contenu', $realDisk->get($storageKey));
        $this->assertDatabaseCount('storage_document_versions', 1);
        $this->assertSame(1, $this->privateDiskRootFileCount());
    }

    public function test_delete_never_invokes_filesystem_delete(): void
    {
        $metadata = $this->storage()->store($this->upload('contenu'));
        $storageKey = $this->storedStorageKey($metadata->documentId);
        $realDisk = $this->app->make('filesystem')->disk('local');

        $disk = Mockery::mock(FilesystemContract::class);
        $disk->shouldNotReceive('delete');
        $this->app->make('filesystem')->set('local', $disk);

        $this->storage()->delete($this->identifier($metadata->documentId));

        $this->assertTrue($realDisk->exists($storageKey));
        $this->assertSame('contenu', $realDisk->get($storageKey));
        $this->assertEquals(
            DocumentStatus::LogicallyDeleted,
            $this->storage()->metadata($this->identifier($metadata->documentId))->status,
        );
    }

    public function test_flysystem_false_return_on_put_is_translated_without_database_row(): void
    {
        $disk = Mockery::mock(FilesystemContract::class);
        $disk->shouldReceive('exists')->andReturn(false);
        $disk->shouldReceive('put')->once()->andReturn(false);
        $disk->shouldNotReceive('delete');
        $this->app->make('filesystem')->set('local', $disk);

        try {
            $this->storage()->store($this->upload('contenu'));
            $this->fail('Un retour false de Flysystem doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame("L'écriture du document a échoué.", $exception->getMessage());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('documents/', $exception->getMessage());
            $this->assertStringNotContainsString($this->storageRoot, $exception->getMessage());
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertDatabaseCount('storage_document_versions', 0);
        $this->assertSame(0, $this->privateDiskRootFileCount());
    }

    public function test_flysystem_true_return_without_actual_file_is_rejected(): void
    {
        $disk = Mockery::mock(FilesystemContract::class);
        $disk->shouldReceive('exists')->andReturn(false);
        $disk->shouldReceive('put')->once()->andReturn(true);
        $disk->shouldNotReceive('delete');
        $this->app->make('filesystem')->set('local', $disk);

        try {
            $this->storage()->store($this->upload('contenu'));
            $this->fail('Une écriture non vérifiable doit échouer.');
        } catch (StorageOperationException $exception) {
            $this->assertSame("L'écriture du document a échoué.", $exception->getMessage());
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertDatabaseCount('storage_document_versions', 0);
    }

    public function test_compensation_failure_preserves_initial_error_and_signals_secondary_failure(): void
    {
        $realDisk = $this->app->make('filesystem')->disk('local');
        $disk = Mockery::mock(FilesystemContract::class);
        $disk->shouldReceive('exists')->andReturnUsing(
            static fn (string $path): bool => $realDisk->exists($path),
        );
        $disk->shouldReceive('put')->andReturnUsing(
            static fn (string $path, string $contents, array $options = []): bool => $realDisk->put($path, $contents, $options),
        );
        $disk->shouldReceive('size')->andReturnUsing(
            static fn (string $path): int => $realDisk->size($path),
        );
        $disk->shouldReceive('get')->andReturnUsing(
            static fn (string $path): ?string => $realDisk->get($path),
        );
        $disk->shouldReceive('delete')->andReturn(false);
        $this->app->make('filesystem')->set('local', $disk);

        $this->createInsertAbortTrigger('storage_document_versions', 'compensation_abort', 'sql-secret-compensation');

        try {
            $this->storage()->store($this->upload('contenu'));
            $this->fail('Un échec de compensation doit échouer explicitement.');
        } catch (StorageOperationException $exception) {
            $this->assertSame(
                'Le dépôt du document a échoué et la suppression compensatoire du fichier a échoué.',
                $exception->getMessage(),
            );
            $this->assertInstanceOf(StorageOperationException::class, $exception->getPrevious());
            $this->assertSame('Le dépôt du document a échoué.', $exception->getPrevious()->getMessage());
            $this->assertStringNotContainsString('sql-secret', $exception->getMessage());
            $this->assertStringNotContainsString('documents/', $exception->getMessage());
            $this->assertStringNotContainsString($this->storageRoot, $exception->getMessage());
        } finally {
            $this->dropTrigger('compensation_abort');
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertDatabaseCount('storage_document_versions', 0);
        $this->assertSame(1, $this->privateDiskRootFileCount());
    }

    public function test_compensation_failure_when_delete_throws_is_explicit(): void
    {
        $realDisk = $this->app->make('filesystem')->disk('local');
        $disk = Mockery::mock(FilesystemContract::class);
        $disk->shouldReceive('exists')->andReturnUsing(
            static fn (string $path): bool => $realDisk->exists($path),
        );
        $disk->shouldReceive('put')->andReturnUsing(
            static fn (string $path, string $contents, array $options = []): bool => $realDisk->put($path, $contents, $options),
        );
        $disk->shouldReceive('size')->andReturnUsing(
            static fn (string $path): int => $realDisk->size($path),
        );
        $disk->shouldReceive('get')->andReturnUsing(
            static fn (string $path): ?string => $realDisk->get($path),
        );
        $disk->shouldReceive('delete')->andThrow(new \RuntimeException('raw filesystem failure secret'));
        $this->app->make('filesystem')->set('local', $disk);

        $this->createInsertAbortTrigger('storage_document_versions', 'compensation_throw_abort', 'sql-secret-compensation');

        try {
            $this->storage()->store($this->upload('contenu'));
            $this->fail('Une exception de compensation doit échouer explicitement.');
        } catch (StorageOperationException $exception) {
            $this->assertSame(
                'Le dépôt du document a échoué et la suppression compensatoire du fichier a échoué.',
                $exception->getMessage(),
            );
            $this->assertSame('Le dépôt du document a échoué.', $exception->getPrevious()?->getMessage());
            $this->assertStringNotContainsString('raw filesystem failure secret', $exception->getMessage());
            $this->assertStringNotContainsString('sql-secret', $exception->getMessage());
        } finally {
            $this->dropTrigger('compensation_throw_abort');
        }

        $this->assertDatabaseCount('storage_documents', 0);
        $this->assertSame(1, $this->privateDiskRootFileCount());
    }

    private function createInsertAbortTrigger(string $table, string $name, string $message): void
    {
        DB::unprepared(
            "CREATE TRIGGER {$name}
            BEFORE INSERT ON {$table}
            BEGIN
                SELECT RAISE(ABORT, '{$message}');
            END;",
        );
    }

    private function dropTrigger(string $name): void
    {
        DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
    }
}
