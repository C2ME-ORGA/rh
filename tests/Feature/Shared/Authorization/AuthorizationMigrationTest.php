<?php

namespace Tests\Feature\Shared\Authorization;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthorizationMigrationTest extends TestCase
{
    public function test_authorization_migrations_can_be_rolled_back_on_isolated_sqlite_memory_database(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--path' => 'database/migrations',
            '--force' => true,
        ]));

        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasTable('roles'));
        $this->assertTrue($schema->hasTable('permissions'));
        $this->assertTrue($schema->hasTable('role_permissions'));
        $this->assertTrue($schema->hasColumn('users', 'role_id'));

        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'sqlite',
            '--path' => 'database/migrations',
            '--step' => 2,
            '--force' => true,
        ]));

        $rollbackOutput = Artisan::output();
        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasTable('users'));
        $this->assertFalse($schema->hasColumn('users', 'role_id'), $rollbackOutput);
        $this->assertFalse($schema->hasTable('role_permissions'));
        $this->assertFalse($schema->hasTable('permissions'));
        $this->assertFalse($schema->hasTable('roles'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }
}
