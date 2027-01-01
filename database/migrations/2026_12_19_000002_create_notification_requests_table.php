<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('producer', 64);
            $table->char('idempotency_key_hash', 64);
            $table->char('fingerprint', 64);
            $table->char('key_id', 64);
            $table->string('notification_type', 100);
            $table->longText('recipient_payload');
            $table->longText('content_payload');
            $table->timestamps();

            $table->unique(
                ['producer', 'idempotency_key_hash'],
                'notification_requests_producer_key_hash_unique',
            );
            $table->index('created_at', 'notification_requests_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_requests');
    }
};
