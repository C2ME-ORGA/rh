<?php

namespace Tests\Integration;

use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SqlNotificationSchemaTest extends SqlNotificationTestCase
{
    /**
     * @return list<string>
     */
    private function notificationMigrationNames(): array
    {
        return [
            '2026_12_19_000001_create_notifications_table',
            '2026_12_19_000002_create_notification_requests_table',
            '2026_12_19_000003_create_notification_distributions_table',
            '2026_12_19_000004_encrypt_existing_notification_payloads',
            '2026_12_19_000005_create_notification_attempts_table',
            '2026_12_19_000006_add_resilience_fields_to_notification_processing',
            '2026_12_19_000007_create_notification_reconciliations_table',
        ];
    }

    public function test_all_migrations_run_from_empty_database_and_record_notification_migrations(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $recorded = DB::table('migrations')->pluck('migration')->all();

        foreach ($this->notificationMigrationNames() as $migration) {
            $this->assertContains($migration, $recorded);
        }

        foreach ([
            'notifications',
            'notification_requests',
            'notification_distributions',
            'notification_attempts',
            'notification_reconciliations',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "La table {$table} doit exister après migration.");
        }

        $this->assertTrue(Schema::hasColumns('notifications', [
            'id',
            'type',
            'notifiable_type',
            'notifiable_id',
            'data',
            'read_at',
            'created_at',
            'updated_at',
        ]));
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
            'next_attempt_at',
            'claim_token',
            'last_dispatched_at',
            'dispatch_count',
            'dispatch_reserved_until',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('notification_attempts', [
            'id',
            'distribution_id',
            'attempt_number',
            'status',
            'result',
            'claim_token',
            'started_at',
            'execution_started_at',
            'completed_at',
            'failure_category',
            'result_code',
            'result_message',
            'provider_reference',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('notification_reconciliations', [
            'id',
            'distribution_id',
            'attempt_id',
            'detected_at',
            'detected_reason',
            'before_status',
            'after_status',
            'decision',
            'justification',
            'evidence_reference',
            'actor_type',
            'actor_id',
            'worker_quiescence_confirmed_at',
            'worker_quiescence_reference',
            'resolved_at',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_expected_indexes_foreign_keys_and_innodb_engine_exist(): void
    {
        $expectedIndexes = [
            'notification_requests' => [
                ['notification_requests_producer_key_hash_unique', ['producer', 'idempotency_key_hash'], true],
                ['notification_requests_created_at_index', ['created_at'], false],
            ],
            'notification_distributions' => [
                ['notification_distributions_request_channel_unique', ['notification_request_id', 'channel'], true],
                ['notification_distributions_status_index', ['status'], false],
                ['notification_distributions_created_at_index', ['created_at'], false],
                ['notification_distributions_claim_token_unique', ['claim_token'], true],
                ['notification_distributions_status_next_attempt_index', ['status', 'next_attempt_at'], false],
                ['notification_distributions_status_dispatch_reserved_index', ['status', 'dispatch_reserved_until'], false],
                ['notification_distributions_status_last_attempt_index', ['status', 'last_attempt_at'], false],
            ],
            'notification_attempts' => [
                ['notification_attempts_distribution_attempt_unique', ['distribution_id', 'attempt_number'], true],
                ['notification_attempts_status_index', ['status'], false],
                ['notification_attempts_claim_token_unique', ['claim_token'], true],
                ['notification_attempts_status_started_index', ['status', 'started_at'], false],
            ],
            'notification_reconciliations' => [
                ['notification_reconciliations_attempt_unique', ['attempt_id'], true],
                ['notification_reconciliations_distribution_index', ['distribution_id'], false],
                ['notification_reconciliations_decision_resolved_index', ['decision', 'resolved_at'], false],
            ],
            'notifications' => [
                ['notifications_notifiable_type_notifiable_id_index', ['notifiable_type', 'notifiable_id'], false],
            ],
        ];

        foreach ($expectedIndexes as $table => $indexes) {
            $actual = collect(Schema::getIndexes($table))->keyBy(
                static fn (array $index): string => strtolower($index['name']),
            );

            foreach ($indexes as [$name, $columns, $unique]) {
                $index = $actual->get(strtolower($name));

                $this->assertNotNull($index, "L’index {$name} doit exister sur {$table}.");
                $this->assertSame($columns, array_map('strtolower', $index['columns']));
                $this->assertSame($unique, $index['unique'], "Le caractère unique de {$name} doit être {$unique}.");
            }
        }

        $this->assertForeignKey('notification_distributions', 'notification_request_id', 'notification_requests');
        $this->assertForeignKey('notification_attempts', 'distribution_id', 'notification_distributions');
        $this->assertForeignKey('notification_reconciliations', 'distribution_id', 'notification_distributions');
        $this->assertForeignKey('notification_reconciliations', 'attempt_id', 'notification_attempts');

        foreach ([
            'notifications',
            'notification_requests',
            'notification_distributions',
            'notification_attempts',
            'notification_reconciliations',
        ] as $table) {
            $engine = DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $table)
                ->value('engine');

            $this->assertSame('innodb', strtolower((string) $engine), "La table {$table} doit utiliser InnoDB.");
        }
    }

    public function test_notification_resilience_and_reconciliation_migrations_can_rollback_and_reapply(): void
    {
        $reconciliationMigration = require database_path('migrations/2026_12_19_000007_create_notification_reconciliations_table.php');
        $resilienceMigration = require database_path('migrations/2026_12_19_000006_add_resilience_fields_to_notification_processing.php');

        $reconciliationMigration->down();
        $resilienceMigration->down();

        $this->assertFalse(Schema::hasTable('notification_reconciliations'));
        $this->assertFalse(Schema::hasColumn('notification_attempts', 'claim_token'));
        $this->assertFalse(Schema::hasColumn('notification_distributions', 'dispatch_reserved_until'));

        $resilienceMigration->up();
        $reconciliationMigration->up();

        $this->assertTrue(Schema::hasTable('notification_reconciliations'));
        $this->assertTrue(Schema::hasColumn('notification_attempts', 'claim_token'));
        $this->assertTrue(Schema::hasColumn('notification_distributions', 'dispatch_reserved_until'));
    }

    public function test_resilience_migration_backfills_legacy_rows_on_real_engine(): void
    {
        $reconciliationMigration = require database_path('migrations/2026_12_19_000007_create_notification_reconciliations_table.php');
        $resilienceMigration = require database_path('migrations/2026_12_19_000006_add_resilience_fields_to_notification_processing.php');

        $reconciliationMigration->down();
        $resilienceMigration->down();

        $now = now()->format('Y-m-d H:i:s');
        $startedAt = '2026-01-02 03:04:05';
        $completedAt = '2026-01-02 03:04:06';
        $requestId = (string) Str::uuid();
        $processingDistributionId = (string) Str::uuid();
        $retryDistributionId = (string) Str::uuid();
        $processingAttemptId = (string) Str::uuid();
        $failedAttemptId = (string) Str::uuid();

        DB::table('notification_requests')->insert([
            'id' => $requestId,
            'producer' => 'employees',
            'idempotency_key_hash' => hash('sha256', 'legacy-request'),
            'fingerprint' => hash('sha256', 'legacy-fingerprint'),
            'key_id' => hash('sha256', 'legacy-key'),
            'notification_type' => 'employees.contract_expiring',
            'recipient_payload' => 'encrypted-recipient-payload',
            'content_payload' => 'encrypted-content-payload',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('notification_distributions')->insert([
            [
                'id' => $processingDistributionId,
                'notification_request_id' => $requestId,
                'channel' => 'internal',
                'position' => 0,
                'status' => 'planned',
                'attempt_count' => 1,
                'last_attempt_at' => $startedAt,
                'processed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $retryDistributionId,
                'notification_request_id' => $requestId,
                'channel' => 'email',
                'position' => 1,
                'status' => 'retry_pending',
                'attempt_count' => 1,
                'last_attempt_at' => $startedAt,
                'processed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('notification_attempts')->insert([
            [
                'id' => $processingAttemptId,
                'distribution_id' => $processingDistributionId,
                'attempt_number' => 1,
                'status' => 'processing',
                'result' => null,
                'started_at' => $startedAt,
                'completed_at' => null,
                'result_code' => null,
                'result_message' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => $failedAttemptId,
                'distribution_id' => $retryDistributionId,
                'attempt_number' => 1,
                'status' => 'completed',
                'result' => 'failed',
                'started_at' => $startedAt,
                'completed_at' => $completedAt,
                'result_code' => 'channel_execution_failed',
                'result_message' => 'Erreur technique legacy.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $resilienceMigration->up();
        $reconciliationMigration->up();

        $this->assertSame(
            $startedAt,
            DB::table('notification_attempts')->where('id', $processingAttemptId)->value('execution_started_at'),
        );
        $this->assertSame('uncertain', DB::table('notification_attempts')->where('id', $failedAttemptId)->value('result'));
        $this->assertSame(
            'uncertain',
            DB::table('notification_attempts')->where('id', $failedAttemptId)->value('failure_category'),
        );
        $this->assertSame('uncertain', DB::table('notification_distributions')->where('id', $retryDistributionId)->value('status'));
        $this->assertNull(
            DB::table('notification_distributions')->where('id', $retryDistributionId)->value('next_attempt_at'),
        );
        $this->assertNull(
            DB::table('notification_distributions')->where('id', $retryDistributionId)->value('claim_token'),
        );
    }

    public function test_existing_notifications_encryption_migration_encrypts_and_restores_rows(): void
    {
        $migration = require database_path('migrations/2026_12_19_000004_encrypt_existing_notification_payloads.php');
        $payload = [
            'title' => 'Titre migration SQL',
            'body' => 'Corps migration SQL',
            'action_label' => null,
            'action_url' => null,
        ];
        $legacyData = json_encode($payload, JSON_THROW_ON_ERROR);
        $notificationId = $this->insertNotification(['data' => $legacyData]);

        $migration->up();

        $encrypted = DB::table('notifications')->where('id', $notificationId)->value('data');
        $this->assertIsString($encrypted);
        $this->assertStringNotContainsString('Titre migration SQL', $encrypted);
        $this->assertSame(
            $payload,
            app(NotificationPayloadCipher::class)->decrypt($encrypted),
        );

        $migration->down();

        $restored = DB::table('notifications')->where('id', $notificationId)->value('data');
        $this->assertIsString($restored);
        $this->assertSame($payload, json_decode($restored, true, 512, JSON_THROW_ON_ERROR));
    }

    private function assertForeignKey(string $table, string $column, string $foreignTable): void
    {
        $foreignKeys = Schema::getForeignKeys($table);
        $matching = collect($foreignKeys)->first(static function (array $foreignKey) use ($column, $foreignTable): bool {
            return array_map('strtolower', $foreignKey['columns']) === [$column]
                && strtolower($foreignKey['foreign_table']) === $foreignTable
                && array_map('strtolower', $foreignKey['foreign_columns']) === ['id'];
        });

        $this->assertNotNull(
            $matching,
            "La clé étrangère {$table}.{$column} vers {$foreignTable}.id doit exister.",
        );
        $this->assertSame('restrict', strtolower((string) $matching['on_delete']));
    }
}
