<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Models\Employee;
use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

abstract class EmployeeTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();
        $this->seed(AuthorizationSeeder::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function employeeData(array $overrides = []): array
    {
        return array_replace([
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
            'personal_phone' => '06 12 34 56 78',
            'personal_email' => 'jeanne.dupont@example.test',
            'marital_status' => 'Célibataire',
            'dependents_count' => 0,
            'company_entry_date' => '2026-01-05',
            'establishment_name' => null,
        ], $overrides);
    }

    protected function makeUser(string $email = 'admin@example.test', ?SystemRole $role = null): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'password' => Hash::make('password'),
        ]);

        if ($role instanceof SystemRole) {
            $this->assignSystemRole($user, $role);
        }

        return $user;
    }

    protected function assignSystemRole(User $user, SystemRole $role): void
    {
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();

        $user->role()->associate($roleModel);
        $user->save();
        $user->unsetRelation('role');
    }

    /**
     * @param  list<string>  $abilities
     */
    protected function grantPermissions(User $user, array $abilities): void
    {
        if ($abilities === []) {
            return;
        }

        $user->refresh();

        $role = $user->role;

        if (! $role instanceof Role || $role->is_system) {
            $role = Role::query()->create([
                'code' => 'test_'.$user->getKey().'_'.Str::lower(Str::random(8)),
                'name' => 'Profil de test',
                'description' => 'Profil non système réservé aux tests de permissions.',
                'is_system' => false,
            ]);

            $user->role()->associate($role);
            $user->save();
            $user->unsetRelation('role');
        }

        $permissionIds = Permission::query()
            ->whereIn('code', $abilities)
            ->pluck('id');

        if ($permissionIds->count() !== count(array_unique($abilities))) {
            throw new RuntimeException('Une permission de test est absente du catalogue persisté.');
        }

        $role->permissions()->syncWithoutDetaching($permissionIds);
    }

    protected function grantAllEmployeePermissions(User $user): void
    {
        $this->assignSystemRole($user, SystemRole::Management);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createEmployeeAs(User $actor, array $overrides = []): Employee
    {
        return app(CreateEmployee::class)->execute($this->employeeData($overrides), $actor);
    }
}
