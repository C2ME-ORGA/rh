<?php

namespace Tests\Feature\Shared\Storage;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class StorageSchemaTest extends StorageServiceTestCase
{
    public function test_storage_tables_columns_indexes_and_foreign_keys_exist(): void
    {
        $this->assertTrue(Schema::hasTable('storage_documents'));
        $this->assertTrue(Schema::hasTable('storage_document_versions'));

        $this->assertTrue(Schema::hasColumns('storage_documents', [
            'id',
            'status',
            'current_version_id',
            'version_count',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));
        $this->assertTrue(Schema::hasColumns('storage_document_versions', [
            'id',
            'document_id',
            'version_number',
            'file_name',
            'mime_type',
            'size_bytes',
            'storage_key',
            'checksum',
            'security_status',
            'security_checked_at',
            'created_at',
        ]));

        $versionIndexes = collect(Schema::getIndexes('storage_document_versions'))
            ->keyBy(static fn (array $index): string => (string) $index['name']);

        foreach ([
            ['storage_document_versions_storage_key_unique', ['storage_key'], true],
            ['storage_document_versions_document_version_unique', ['document_id', 'version_number'], true],
            ['storage_document_versions_document_id_unique', ['document_id', 'id'], true],
            ['storage_document_versions_created_at_index', ['created_at'], false],
        ] as [$name, $columns, $unique]) {
            $index = $versionIndexes->get($name);
            $this->assertIsArray($index, "Index attendu absent : {$name}");
            $this->assertSame($columns, array_map('strtolower', $index['columns']));
            $this->assertSame($unique, $index['unique']);
        }

        $documentIndexes = collect(Schema::getIndexes('storage_documents'))
            ->keyBy(static fn (array $index): string => (string) $index['name']);

        foreach ([
            ['storage_documents_status_index', ['status'], false],
            ['storage_documents_deleted_at_index', ['deleted_at'], false],
            ['storage_documents_current_version_id_index', ['current_version_id'], false],
        ] as [$name, $columns, $unique]) {
            $index = $documentIndexes->get($name);
            $this->assertIsArray($index, "Index attendu absent : {$name}");
            $this->assertSame($columns, array_map('strtolower', $index['columns']));
            $this->assertSame($unique, $index['unique']);
        }

        $versionForeignKeys = collect(Schema::getForeignKeys('storage_document_versions'));
        $this->assertTrue($versionForeignKeys->contains(
            static fn (array $foreignKey): bool => array_map('strtolower', $foreignKey['columns']) === ['document_id']
                && strtolower((string) $foreignKey['foreign_table']) === 'storage_documents'
                && array_map('strtolower', $foreignKey['foreign_columns']) === ['id']
                && strtolower((string) $foreignKey['on_delete']) === 'restrict',
        ));

        $documentForeignKeys = collect(Schema::getForeignKeys('storage_documents'));
        $this->assertTrue($documentForeignKeys->contains(
            static fn (array $foreignKey): bool => array_map('strtolower', $foreignKey['columns']) === ['id', 'current_version_id']
                && strtolower((string) $foreignKey['foreign_table']) === 'storage_document_versions'
                && array_map('strtolower', $foreignKey['foreign_columns']) === ['document_id', 'id']
                && strtolower((string) $foreignKey['on_delete']) === 'restrict',
        ));
    }

    public function test_storage_migrations_can_roll_back_and_reapply(): void
    {
        $documentsMigration = require database_path('migrations/2026_12_19_000008_create_storage_documents_table.php');
        $versionsMigration = require database_path('migrations/2026_12_19_000009_create_storage_document_versions_table.php');

        $versionsMigration->down();
        $documentsMigration->down();

        $this->assertFalse(Schema::hasTable('storage_document_versions'));
        $this->assertFalse(Schema::hasTable('storage_documents'));

        $documentsMigration->up();
        $versionsMigration->up();

        $this->assertTrue(Schema::hasTable('storage_documents'));
        $this->assertTrue(Schema::hasTable('storage_document_versions'));
    }

    public function test_database_constraints_reject_duplicate_version_number_orphan_and_cross_document_version(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $documentId = (string) Str::uuid();
        $otherDocumentId = (string) Str::uuid();
        $versionId = (string) Str::uuid();
        $otherVersionId = (string) Str::uuid();

        DB::table('storage_documents')->insert([
            [
                'id' => $documentId,
                'status' => 'active',
                'current_version_id' => null,
                'version_count' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => $otherDocumentId,
                'status' => 'active',
                'current_version_id' => null,
                'version_count' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $version = [
            'id' => $versionId,
            'document_id' => $documentId,
            'version_number' => 1,
            'file_name' => 'contrat.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 7,
            'storage_key' => 'documents/'.$documentId.'/'.$versionId.'.blob',
            'checksum' => hash('sha256', 'contenu'),
            'security_status' => 'not_scanned',
            'security_checked_at' => null,
            'created_at' => $now,
        ];

        DB::table('storage_document_versions')->insert($version);

        $this->assertQueryRejected(fn () => DB::table('storage_document_versions')->insert([
            ...$version,
            'id' => (string) Str::uuid(),
            'storage_key' => 'documents/'.$documentId.'/'.Str::uuid().'.blob',
        ]), 'Un doublon de numéro de version doit être refusé.');

        $this->assertQueryRejected(fn () => DB::table('storage_document_versions')->insert([
            ...$version,
            'id' => (string) Str::uuid(),
            'document_id' => (string) Str::uuid(),
            'storage_key' => 'documents/'.Str::uuid().'/'.Str::uuid().'.blob',
        ]), 'Une version orpheline doit être refusée.');

        DB::table('storage_document_versions')->insert([
            ...$version,
            'id' => $otherVersionId,
            'document_id' => $otherDocumentId,
            'storage_key' => 'documents/'.$otherDocumentId.'/'.$otherVersionId.'.blob',
        ]);

        $this->assertQueryRejected(
            fn () => DB::table('storage_documents')->where('id', $documentId)->update([
                'current_version_id' => $otherVersionId,
            ]),
            'Un document ne doit pas référencer la version d’un autre document.',
        );

        DB::table('storage_documents')->where('id', $documentId)->update([
            'current_version_id' => $versionId,
        ]);

        $this->assertSame(
            $versionId,
            DB::table('storage_documents')->where('id', $documentId)->value('current_version_id'),
        );
    }

    private function assertQueryRejected(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail($message);
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
