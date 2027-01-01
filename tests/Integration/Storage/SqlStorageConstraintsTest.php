<?php

namespace Tests\Integration\Storage;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SqlStorageConstraintsTest extends SqlStorageTestCase
{
    public function test_foreign_keys_uniques_and_restrict_deletes_are_enforced(): void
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
            'version_number' => 2,
        ]), 'Un doublon de référence de stockage doit être refusé.');

        $orphanDocumentId = (string) Str::uuid();
        $orphanVersionId = (string) Str::uuid();
        $this->assertQueryRejected(fn () => DB::table('storage_document_versions')->insert([
            ...$version,
            'id' => $orphanVersionId,
            'document_id' => $orphanDocumentId,
            'storage_key' => 'documents/'.$orphanDocumentId.'/'.$orphanVersionId.'.blob',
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

        $this->assertQueryRejected(
            fn () => DB::table('storage_documents')->where('id', $documentId)->delete(),
            'La suppression d’un document référencé par ses versions doit être refusée.',
        );
        $this->assertQueryRejected(
            fn () => DB::table('storage_document_versions')->where('id', $versionId)->delete(),
            'La suppression d’une version courante référencée doit être refusée.',
        );

        $this->assertSame(2, DB::table('storage_documents')->count());
        $this->assertSame(2, DB::table('storage_document_versions')->count());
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
