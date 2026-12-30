<?php

use App\Shared\Notifications\Support\NotificationNativePayloadMigrator;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(NotificationNativePayloadMigrator::class)->encryptExistingRows();
    }

    public function down(): void
    {
        app(NotificationNativePayloadMigrator::class)->restorePlaintextRows();
    }
};
