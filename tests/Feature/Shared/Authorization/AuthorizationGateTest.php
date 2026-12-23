<?php

namespace Tests\Feature\Shared\Authorization;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AuthorizationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    public function test_management_profile_is_authorized_through_service_and_native_gate(): void
    {
        $user = $this->makeUserWithRole(SystemRole::Management);
        $service = $this->app->make(AuthorizationService::class);

        $this->assertTrue($service->hasPermission($user, 'employees.view'));
        $this->assertTrue(Gate::forUser($user)->allows('employees.view'));
        $this->assertTrue($user->can('employees.view'));
        Gate::forUser($user)->authorize('employees.view');
        $this->addToAssertionCount(1);
    }

    public function test_technical_admin_does_not_receive_employee_permissions_through_gate(): void
    {
        $user = $this->makeUserWithRole(SystemRole::TechnicalAdmin);

        $this->assertTrue(Gate::forUser($user)->allows(AuthorizationPermissions::ROLES_VIEW));
        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
        $this->assertFalse($user->can('employees.bank-details.view'));
    }

    public function test_user_without_profile_is_denied_by_service_and_gate(): void
    {
        $user = User::factory()->create();
        $service = $this->app->make(AuthorizationService::class);

        $this->assertFalse($service->hasPermission($user, 'employees.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
        $this->assertFalse($user->can('employees.view'));
    }

    public function test_employee_profile_has_only_self_view_permission_through_gate(): void
    {
        $user = $this->makeUserWithRole(SystemRole::Employee);

        $this->assertTrue(Gate::forUser($user)->allows('employees.self.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.update'));
        $this->assertFalse($user->can('employees.create'));
        $this->assertFalse($user->can(AuthorizationPermissions::ROLES_VIEW));
    }

    public function test_user_with_profile_without_any_permission_is_denied(): void
    {
        $role = Role::query()->create([
            'code' => 'empty_profile',
            'name' => 'Profil sans permission',
            'is_system' => false,
        ]);
        $user = User::factory()->create();
        $user->role()->associate($role);
        $user->save();

        $this->assertFalse(Gate::forUser($user)->allows('employees.self.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
    }

    public function test_user_with_unknown_profile_is_denied(): void
    {
        $role = Role::query()->create([
            'code' => 'unknown_profile',
            'name' => 'Profil inconnu',
            'is_system' => false,
        ]);

        $user = User::factory()->create();
        $user->role()->associate($role);
        $user->save();

        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
    }

    public function test_unknown_permission_and_malformed_code_are_denied(): void
    {
        $user = $this->makeUserWithRole(SystemRole::Management);

        $this->assertFalse(Gate::forUser($user)->allows('employees.unknown'));
        $this->assertFalse(Gate::forUser($user)->allows('unknown.permission'));
        $this->assertFalse(Gate::forUser($user)->allows('EMPLOYEES.VIEW'));
        $this->assertFalse(Gate::forUser($user)->allows('employees'));

        $this->expectException(AuthorizationException::class);

        Gate::forUser($user)->authorize('employees.unknown');
    }

    public function test_permission_present_in_database_but_absent_from_registry_is_denied_by_gate(): void
    {
        $role = Role::query()->where('code', SystemRole::Management->value)->firstOrFail();
        $permission = Permission::query()->create([
            'code' => 'legacy.audit',
            'name' => 'Permission historique',
            'domain' => 'legacy',
            'is_sensitive' => false,
        ]);
        $role->permissions()->attach($permission);

        $user = $this->makeUserWithRole(SystemRole::Management);

        $this->assertTrue($user->can('employees.view'));
        $this->assertFalse(Gate::forUser($user)->allows('legacy.audit'));
    }

    public function test_declared_permission_absent_from_database_is_denied_by_gate(): void
    {
        $user = $this->makeUserWithRole(SystemRole::Management);

        $this->assertTrue(Gate::forUser($user)->allows('employees.view'));

        Permission::query()->where('code', 'employees.view')->delete();

        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
    }

    public function test_permission_not_assigned_to_profile_is_denied_by_gate(): void
    {
        $management = $this->makeUserWithRole(SystemRole::Management);
        $technicalAdmin = $this->makeUserWithRole(SystemRole::TechnicalAdmin);

        $this->assertFalse(Gate::forUser($management)->allows(AuthorizationPermissions::ROLES_MANAGE));
        $this->assertFalse(Gate::forUser($technicalAdmin)->allows('employees.view'));
    }

    public function test_unauthenticated_user_is_denied_by_gate(): void
    {
        $this->assertFalse(Gate::allows('employees.view'));
        $this->assertFalse($this->app->make(AuthorizationService::class)->hasPermission(
            User::factory()->create(),
            'employees.view',
        ));

        $this->expectException(AuthorizationException::class);

        Gate::authorize('employees.view');
    }

    public function test_artificial_gate_definition_cannot_override_permission_denial(): void
    {
        $user = $this->makeUserWithRole(SystemRole::TechnicalAdmin);

        Gate::define('employees.view', fn (): bool => true);

        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
    }

    private function makeUserWithRole(SystemRole $role): User
    {
        $user = User::factory()->create();
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }
}
