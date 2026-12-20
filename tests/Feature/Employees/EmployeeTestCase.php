<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Policies\EmployeePolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

abstract class EmployeeTestCase extends TestCase
{
    use RefreshDatabase;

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

    protected function makeUser(string $email = 'admin@example.test'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make('password'),
        ]);
    }

    /**
     * @param  list<string>  $abilities
     */
    protected function grantPermissions(User $user, array $abilities): void
    {
        foreach ($abilities as $ability) {
            Gate::define($ability, fn (User $candidate): bool => $candidate->is($user));
        }
    }

    protected function grantAllEmployeePermissions(User $user): void
    {
        $this->grantPermissions($user, [
            EmployeePolicy::ABILITY_VIEW,
            EmployeePolicy::ABILITY_CREATE,
            EmployeePolicy::ABILITY_UPDATE,
            EmployeePolicy::ABILITY_DEACTIVATE,
            EmployeePolicy::ABILITY_VIEW_BANK_DETAILS,
            EmployeePolicy::ABILITY_UPDATE_BANK_DETAILS,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createEmployeeAs(User $actor, array $overrides = []): Employee
    {
        Gate::define(EmployeePolicy::ABILITY_CREATE, fn (User $candidate): bool => $candidate->is($actor));

        return app(CreateEmployee::class)->execute($this->employeeData($overrides), $actor);
    }
}
