<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_document_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('document_id');
            $table->unsignedInteger('version_number');
            $table->string('file_name', 255);
            $table->string('mime_type', 127);
            $table->unsignedBigInteger('size_bytes');
            $table->string('storage_key', 255);
            $table->char('checksum', 64);
            $table->string('security_status', 32)->default('not_scanned');
            $table->timestamp('security_checked_at')->nullable();
            $table->timestamp('created_at');

            $table->foreign('document_id', 'storage_document_versions_document_id_foreign')
                ->references('id')
                ->on('storage_documents')
                ->restrictOnDelete();

            $table->unique(
                'storage_key',
                'storage_document_versions_storage_key_unique',
            );
            $table->unique(
                ['document_id', 'version_number'],
                'storage_document_versions_document_version_unique',
            );
            $table->unique(
                ['document_id', 'id'],
                'storage_document_versions_document_id_unique',
            );
            $table->index('created_at', 'storage_document_versions_created_at_index');
        });

        Schema::table('storage_documents', function (Blueprint $table): void {
            $table->foreign(
                ['id', 'current_version_id'],
                'storage_documents_current_version_foreign',
            )
                ->references(['document_id', 'id'])
                ->on('storage_document_versions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            Schema::table('storage_documents', function (Blueprint $table): void {
                $table->dropForeign('storage_documents_current_version_foreign');
            });

            Schema::dropIfExists('storage_document_versions');

            return;
        }

        Schema::disableForeignKeyConstraints();

        try {
            Schema::dropIfExists('storage_document_versions');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
