<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationRequest;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class NotificationRegistrySchemaTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('s', 32)),
            'app.previous_keys' => [],
        ]);
    }

    public function test_registry_tables_and_models_expose_expected_relations_and_casts(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        $request = NotificationRequest::query()
            ->with('distributions')
            ->findOrFail($result->requestId);

        $this->assertSame('employees', $request->producer);
        $this->assertSame('employees.contract_expiring', $request->notification_type);
        $this->assertCount(2, $request->distributions);
        $this->assertSame(NotificationChannel::Internal, $request->distributions[0]->channel);
        $this->assertSame(NotificationChannel::Email, $request->distributions[1]->channel);
        $this->assertSame(NotificationDistributionStatus::Planned, $request->distributions[0]->status);
        $this->assertSame($request->id, $request->distributions[0]->request->id);

        $array = $request->toArray();
        $this->assertArrayNotHasKey('idempotency_key_hash', $array);
        $this->assertArrayNotHasKey('fingerprint', $array);
        $this->assertArrayNotHasKey('key_id', $array);
        $this->assertArrayNotHasKey('recipient_payload', $array);
        $this->assertArrayNotHasKey('content_payload', $array);

        $this->assertTrue(Schema::hasColumns('notification_requests', [
            'id',
            'producer',
            'idempotency_key_hash',
            'fingerprint',
            'key_id',
            'notification_type',
            'recipient_payload',
            'content_payload',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('notification_distributions', [
            'id',
            'notification_request_id',
            'channel',
            'position',
            'status',
            'attempt_count',
            'last_attempt_at',
            'processed_at',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_restrictive_foreign_key_prevents_deleting_request_with_distributions(): void
    {
        $recipient = $this->createRecipient();
        $result = $this->dispatch($this->request(userId: $recipient->id));

        $this->expectException(QueryException::class);

        DB::table('notification_requests')
            ->where('id', $result->requestId)
            ->delete();
    }

    public function test_registry_migrations_can_be_rolled_back_and_reapplied(): void
    {
        $requestsMigration = require database_path('migrations/2026_12_19_000002_create_notification_requests_table.php');
        $distributionsMigration = require database_path('migrations/2026_12_19_000003_create_notification_distributions_table.php');
        $attemptsMigration = require database_path('migrations/2026_12_19_000005_create_notification_attempts_table.php');

        $attemptsMigration->down();
        $distributionsMigration->down();
        $requestsMigration->down();

        try {
            $this->assertFalse(Schema::hasTable('notification_requests'));
            $this->assertFalse(Schema::hasTable('notification_distributions'));
            $this->assertFalse(Schema::hasTable('notification_attempts'));
        } finally {
            $requestsMigration->up();
            $distributionsMigration->up();
            $attemptsMigration->up();
        }

        $this->assertTrue(Schema::hasTable('notification_requests'));
        $this->assertTrue(Schema::hasTable('notification_distributions'));
        $this->assertTrue(Schema::hasTable('notification_attempts'));
    }

    public function test_native_backfill_migration_wrapper_encrypts_and_restores_existing_rows(): void
    {
        $migration = require database_path('migrations/2026_12_19_000004_encrypt_existing_notification_payloads.php');
        $id = (string) Str::uuid();
        $payload = [
            'title' => 'Titre avant migration',
            'body' => 'Corps avant migration',
            'action_label' => null,
            'action_url' => null,
        ];
        $legacyData = json_encode($payload, JSON_THROW_ON_ERROR);
        $now = now();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'employees.contract_expiring',
            'notifiable_type' => User::class,
            'notifiable_id' => 1,
            'data' => $legacyData,
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $migration->up();

        $encrypted = DB::table('notifications')->where('id', $id)->value('data');
        $this->assertIsString($encrypted);
        $this->assertStringNotContainsString('Titre avant migration', $encrypted);
        $this->assertSame(
            $payload,
            $this->app->make(NotificationPayloadCipher::class)->decrypt($encrypted),
        );

        $migration->down();

        $restored = DB::table('notifications')->where('id', $id)->value('data');
        $this->assertIsString($restored);
        $this->assertSame(
            $payload,
            json_decode($restored, true, 512, JSON_THROW_ON_ERROR),
        );
    }
}
