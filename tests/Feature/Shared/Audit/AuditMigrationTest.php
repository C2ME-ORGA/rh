<?php

namespace Tests\Feature\Shared\Audit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class AuditMigrationTest extends TestCase
{
    public function test_audit_migration_can_be_applied_and_rollback_refuses_to_drop_history_on_isolated_sqlite_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $migrationPath = 'database/migrations/2026_12_19_000000_create_activity_log_table.php';

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--path' => $migrationPath,
            '--force' => true,
        ]));

        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasTable('activity_log'));
        $this->assertTrue($schema->hasColumns('activity_log', [
            'id',
            'event_uuid',
            'log_name',
            'description',
            'subject_type',
            'subject_id',
            'event',
            'causer_type',
            'causer_id',
            'correlation_id',
            'attribute_changes',
            'properties',
            'created_at',
            'updated_at',
        ]));

        $now = now();

        DB::connection('sqlite')->table('activity_log')->insert([
            'event_uuid' => (string) Str::uuid(),
            'log_name' => 'audit',
            'description' => 'user.created',
            'correlation_id' => (string) Str::uuid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $exception = null;

        try {
            Artisan::call('migrate:rollback', [
                '--database' => 'sqlite',
                '--path' => $migrationPath,
                '--force' => true,
            ]);
        } catch (LogicException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(LogicException::class, $exception);
        $this->assertStringContainsString('historique Audit', $exception->getMessage());
        $this->assertStringContainsString('rollback', $exception->getMessage());

        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasTable('activity_log'));
        $this->assertSame(1, DB::connection('sqlite')->table('activity_log')->count());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_audit_migration_down_refuses_deletion_even_when_no_history_exists(): void
    {
        $migration = require base_path('database/migrations/2026_12_19_000000_create_activity_log_table.php');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('rollback Laravel standard');

        $migration->down();
    }
}
