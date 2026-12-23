<?php

namespace Tests\Feature\Employees;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeUserMigrationTest extends TestCase
{
    public function test_employee_user_association_migration_can_be_rolled_back_preserving_existing_rows_on_isolated_sqlite_memory(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ]));

        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasColumn('employees', 'user_id'));

        $now = now();

        $userId = DB::table('users')->insertGetId([
            'name' => 'Compte existant',
            'email' => 'existing@example.test',
            'password' => 'hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => '0001',
            'birth_name' => 'Dupont',
            'usage_name' => null,
            'first_names' => 'Jeanne',
            'birth_date' => '1990-04-12',
            'birth_place' => 'Lyon',
            'address' => '10 rue de la République',
            'address_complement' => null,
            'postal_code' => '69001',
            'city' => 'Lyon',
            'country_code' => 'FR',
            'personal_phone' => '0612345678',
            'personal_email' => 'jeanne@example.test',
            'marital_status' => 'Célibataire',
            'dependents_count' => 0,
            'company_entry_date' => '2026-01-05',
            'establishment_name' => null,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'sqlite',
            '--step' => 1,
            '--force' => true,
        ]));

        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasTable('users'));
        $this->assertTrue($schema->hasTable('employees'));
        $this->assertFalse($schema->hasColumn('employees', 'user_id'));
        $this->assertDatabaseHas('users', ['id' => $userId]);
        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'employee_number' => '0001',
        ]);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }
}
