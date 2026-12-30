<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_distributions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('notification_request_id');
            $table->string('channel', 16);
            $table->unsignedSmallInteger('position');
            $table->string('status', 32)->default('planned');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->foreign('notification_request_id')
                ->references('id')
                ->on('notification_requests')
                ->restrictOnDelete();

            $table->unique(
                ['notification_request_id', 'channel'],
                'notification_distributions_request_channel_unique',
            );
            $table->index('status', 'notification_distributions_status_index');
            $table->index('created_at', 'notification_distributions_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_distributions');
    }
};
