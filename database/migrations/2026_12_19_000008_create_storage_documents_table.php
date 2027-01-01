<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('status', 32)->default('active');
            $table->uuid('current_version_id')->nullable();
            $table->unsignedInteger('version_count');
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();

            $table->index('status', 'storage_documents_status_index');
            $table->index('deleted_at', 'storage_documents_deleted_at_index');
            $table->index('current_version_id', 'storage_documents_current_version_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_documents');
    }
};
