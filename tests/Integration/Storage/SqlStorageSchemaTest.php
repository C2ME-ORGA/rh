<?php

namespace Tests\Integration\Storage;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SqlStorageSchemaTest extends SqlStorageTestCase
{
    public function test_all_migrations_run_from_empty_database_and_create_storage_schema(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $recorded = DB::table('migrations')->pluck('migration')->all();
        $this->assertContains('2026_12_19_000008_create_storage_documents_table', $recorded);
        $this->assertContains('2026_12_19_000009_create_storage_document_versions_table', $recorded);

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
    }

    public function test_expected_indexes_foreign_keys_and_innodb_engine_exist(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $expectedIndexes = [
            'storage_documents' => [
                ['storage_documents_status_index', ['status'], false],
                ['storage_documents_deleted_at_index', ['deleted_at'], false],
                ['storage_documents_current_version_id_index', ['current_version_id'], false],
            ],
            'storage_document_versions' => [
                ['storage_document_versions_storage_key_unique', ['storage_key'], true],
                ['storage_document_versions_document_version_unique', ['document_id', 'version_number'], true],
                ['storage_document_versions_document_id_unique', ['document_id', 'id'], true],
                ['storage_document_versions_created_at_index', ['created_at'], false],
            ],
        ];

        foreach ($expectedIndexes as $table => $indexes) {
            $actual = collect(Schema::getIndexes($table))->keyBy(
                static fn (array $index): string => strtolower((string) $index['name']),
            );

            foreach ($indexes as [$name, $columns, $unique]) {
                $index = $actual->get(strtolower($name));

                $this->assertIsArray($index, "L’index {$name} doit exister sur {$table}.");
                $this->assertSame($columns, array_map('strtolower', $index['columns']));
                $this->assertSame($unique, $index['unique']);
            }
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

        foreach (['storage_documents', 'storage_document_versions'] as $table) {
            $engine = DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $table)
                ->value('engine');

            $this->assertSame('innodb', strtolower((string) $engine), "La table {$table} doit utiliser InnoDB.");
        }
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
}
