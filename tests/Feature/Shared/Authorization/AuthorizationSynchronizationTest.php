<?php

namespace Tests\Feature\Shared\Authorization;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Services\PermissionRegistry;
use App\Shared\Authorization\Services\PermissionSynchronizer;
use App\Shared\Authorization\Services\RoleSynchronizer;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use App\Shared\Authorization\Support\SystemRoleMatrix;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Database\Seeders\Authorization\PermissionSeeder;
use Database\Seeders\Authorization\RolePermissionSeeder;
use Database\Seeders\Authorization\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class AuthorizationSynchronizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_roles_are_created_idempotently_without_permissions_or_user_assignments(): void
    {
        $user = User::factory()->create();

        $this->seed(RoleSeeder::class);

        $firstRoles = Role::query()->orderBy('code')->get()->keyBy('code');

        $this->assertSame(
            ['employee', 'management', 'technical_admin'],
            $firstRoles->keys()->all(),
        );
        $this->assertSame(SystemRole::Employee->label(), $firstRoles['employee']->name);
        $this->assertSame(SystemRole::Management->label(), $firstRoles['management']->name);
        $this->assertSame(SystemRole::TechnicalAdmin->label(), $firstRoles['technical_admin']->name);
        $this->assertTrue($firstRoles->every(fn (Role $role): bool => $role->is_system));
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertNull($user->fresh()?->role_id);

        $this->seed(RoleSeeder::class);

        $secondRoles = Role::query()->orderBy('code')->get()->keyBy('code');

        $this->assertCount(3, $secondRoles);
        $this->assertSame(
            $firstRoles->map(fn (Role $role): int => $role->getKey())->all(),
            $secondRoles->map(fn (Role $role): int => $role->getKey())->all(),
        );
    }

    public function test_role_synchronizer_refuses_to_reuse_a_system_role_code_for_a_custom_role(): void
    {
        Role::query()->create([
            'code' => SystemRole::Management->value,
            'name' => 'Profil métier non système',
            'is_system' => false,
        ]);

        $this->expectException(LogicException::class);

        $this->app->make(RoleSynchronizer::class)->sync();
    }

    public function test_system_roles_are_protected_against_deletion_and_identity_changes(): void
    {
        $this->seed(RoleSeeder::class);

        $role = Role::query()->where('code', SystemRole::Management->value)->firstOrFail();

        try {
            $role->code = 'direction';
            $role->save();
            $this->fail('Le code d’un profil système doit être immuable.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $role = $role->fresh();
        $this->assertInstanceOf(Role::class, $role);
        $this->assertSame(SystemRole::Management->value, $role->code);

        try {
            $role->is_system = false;
            $role->save();
            $this->fail('Le statut système d’un profil doit être immuable.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $role = $role->fresh();
        $this->assertInstanceOf(Role::class, $role);
        $this->assertTrue($role->is_system);

        try {
            $role->delete();
            $this->fail('Un profil système ne doit pas pouvoir être supprimé.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $this->assertDatabaseHas('roles', [
            'id' => $role->getKey(),
            'code' => SystemRole::Management->value,
            'is_system' => true,
        ]);
    }

    public function test_initial_permissions_are_declared_and_persisted_idempotently(): void
    {
        $this->assertCount(12, $this->app->make(PermissionRegistry::class)->all());

        $this->seed(PermissionSeeder::class);

        $firstPermissions = Permission::query()->orderBy('code')->get()->keyBy('code');

        $this->assertCount(12, $firstPermissions);
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertSame(
            [
                AuthorizationPermissions::ASSIGNMENTS_MANAGE,
                AuthorizationPermissions::PERMISSIONS_MANAGE,
                AuthorizationPermissions::PERMISSIONS_VIEW,
                AuthorizationPermissions::ROLES_MANAGE,
                AuthorizationPermissions::ROLES_VIEW,
                'employees.bank-details.update',
                'employees.bank-details.view',
                'employees.create',
                'employees.deactivate',
                'employees.self.view',
                'employees.update',
                'employees.view',
            ],
            $firstPermissions->keys()->sort()->values()->all(),
        );

        $sensitiveCodes = Permission::query()
            ->where('is_sensitive', true)
            ->orderBy('code')
            ->pluck('code')
            ->all();

        $this->assertSame([
            AuthorizationPermissions::ASSIGNMENTS_MANAGE,
            AuthorizationPermissions::PERMISSIONS_MANAGE,
            AuthorizationPermissions::PERMISSIONS_VIEW,
            AuthorizationPermissions::ROLES_MANAGE,
            AuthorizationPermissions::ROLES_VIEW,
            'employees.bank-details.update',
            'employees.bank-details.view',
        ], $sensitiveCodes);

        $this->seed(PermissionSeeder::class);

        $this->assertSame(
            $firstPermissions->map(fn (Permission $permission): int => $permission->getKey())->all(),
            Permission::query()->orderBy('code')->pluck('id', 'code')->map(
                fn (mixed $id): int => (int) $id,
            )->all(),
        );
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_permission_synchronizer_updates_only_non_sensitive_metadata(): void
    {
        Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Ancien libellé',
            'description' => 'Ancienne description.',
            'domain' => 'employees',
            'is_sensitive' => false,
        ]);

        $firstResult = $this->app->make(PermissionSynchronizer::class)->sync();

        $this->assertContains('employees.view', $firstResult['updated']);
        $permission = Permission::query()->where('code', 'employees.view')->firstOrFail();
        $this->assertSame('Consulter les salariés', $permission->name);
        $this->assertSame('Accéder à la liste et aux dossiers des salariés.', $permission->description);
        $this->assertFalse($permission->is_sensitive);

        $secondResult = $this->app->make(PermissionSynchronizer::class)->sync();

        $this->assertSame([], $secondResult['created']);
        $this->assertSame([], $secondResult['updated']);
        $this->assertCount(12, $secondResult['unchanged']);
    }

    public function test_permission_synchronizer_reports_historical_undeclared_permissions_without_deleting_them(): void
    {
        $legacy = Permission::query()->create([
            'code' => 'legacy.audit',
            'name' => 'Permission historique',
            'domain' => 'legacy',
            'is_sensitive' => false,
        ]);

        $result = $this->app->make(PermissionSynchronizer::class)->sync();

        $this->assertContains('legacy.audit', $result['undeclared']);
        $this->assertDatabaseHas('permissions', [
            'id' => $legacy->getKey(),
            'code' => 'legacy.audit',
        ]);
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_permission_seeder_warns_about_historical_undeclared_permission(): void
    {
        $legacy = Permission::query()->create([
            'code' => 'legacy.audit',
            'name' => 'Permission historique',
            'domain' => 'legacy',
            'is_sensitive' => false,
        ]);

        $this->artisan('db:seed', [
            '--class' => PermissionSeeder::class,
            '--force' => true,
        ])
            ->expectsOutputToContain('Permission présente en base mais absente du registre : legacy.audit')
            ->assertSuccessful();

        $this->assertDatabaseHas('permissions', [
            'id' => $legacy->getKey(),
            'code' => 'legacy.audit',
        ]);
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_permission_synchronizer_detects_existing_domain_inconsistency_atomically(): void
    {
        DB::table('permissions')->insert([
            'code' => 'employees.view',
            'name' => 'Permission incohérente',
            'description' => null,
            'domain' => 'vehicles',
            'is_sensitive' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->app->make(PermissionSynchronizer::class)->sync();

            $this->fail('Une incohérence de domaine doit être détectée.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $this->assertDatabaseCount('permissions', 1);
        $this->assertDatabaseHas('permissions', [
            'code' => 'employees.view',
            'domain' => 'vehicles',
        ]);
    }

    public function test_permission_synchronizer_detects_sensitivity_inconsistency_without_downgrading_or_upgrading_silently(): void
    {
        DB::table('permissions')->insert([
            'code' => 'employees.bank-details.view',
            'name' => 'Permission incohérente',
            'description' => null,
            'domain' => 'employees',
            'is_sensitive' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->app->make(PermissionSynchronizer::class)->sync();

            $this->fail('Une incohérence de sensibilité doit être détectée.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $this->assertDatabaseCount('permissions', 1);
        $this->assertDatabaseHas('permissions', [
            'code' => 'employees.bank-details.view',
            'is_sensitive' => false,
        ]);
    }

    public function test_authorization_seeder_builds_explicit_matrix_idempotently_without_implicit_grants(): void
    {
        $user = User::factory()->create();

        $this->seed(AuthorizationSeeder::class);

        $roles = Role::query()->get()->keyBy('code');
        $permissions = Permission::query()->get()->keyBy('code');

        $this->assertCount(3, $roles);
        $this->assertCount(12, $permissions);
        $this->assertDatabaseCount('role_permissions', 12);
        $this->assertNull($user->fresh()?->role_id);

        foreach (SystemRoleMatrix::all() as $roleCode => $expectedCodes) {
            $actualCodes = $roles[$roleCode]
                ->permissions()
                ->pluck('permissions.code')
                ->sort()
                ->values()
                ->all();

            sort($expectedCodes);

            $this->assertSame($expectedCodes, $actualCodes);
        }

        $this->assertNotContains(
            'employees.view',
            $roles[SystemRole::TechnicalAdmin->value]
                ->permissions()
                ->pluck('permissions.code')
                ->all(),
        );
        $this->assertNotContains(
            AuthorizationPermissions::ROLES_MANAGE,
            $roles[SystemRole::Management->value]
                ->permissions()
                ->pluck('permissions.code')
                ->all(),
        );
        $this->assertSame(
            ['employees.self.view'],
            $roles[SystemRole::Employee->value]
                ->permissions()
                ->pluck('permissions.code')
                ->all(),
        );

        $roleIds = $roles->map(fn (Role $role): int => $role->getKey())->all();
        $permissionIds = $permissions->map(fn (Permission $permission): int => $permission->getKey())->all();

        $this->seed(AuthorizationSeeder::class);

        $this->assertSame(
            $roleIds,
            Role::query()->get()->keyBy('code')->map(fn (Role $role): int => $role->getKey())->all(),
        );
        $this->assertSame(
            $permissionIds,
            Permission::query()->get()->keyBy('code')->map(
                fn (Permission $permission): int => $permission->getKey(),
            )->all(),
        );
        $this->assertDatabaseCount('role_permissions', 12);
    }

    public function test_role_permission_seeder_refuses_to_assign_declared_permission_missing_from_database(): void
    {
        $this->seed(RoleSeeder::class);

        try {
            $this->seed(RolePermissionSeeder::class);

            $this->fail('Une permission déclarée absente de la base ne doit pas être attribuée.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_authorization_service_refuses_declared_permission_missing_from_database(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $user = User::factory()->create();
        $user->role()->associate(
            Role::query()->where('code', SystemRole::Management->value)->firstOrFail(),
        );
        $user->save();

        $service = $this->app->make(AuthorizationService::class);

        $this->assertTrue($service->hasPermission($user, 'employees.view'));

        Permission::query()->where('code', 'employees.view')->delete();

        $this->assertFalse($service->hasPermission($user, 'employees.view'));

        $this->expectException(AuthorizationException::class);

        $service->authorize($user, 'employees.view');
    }

    public function test_authorization_service_refuses_permission_missing_from_registry_even_when_present_and_attached_in_database(): void
    {
        $role = Role::query()->create([
            'code' => SystemRole::Management->value,
            'name' => 'Profil de test',
            'is_system' => true,
        ]);
        $permission = Permission::query()->create([
            'code' => 'legacy.audit',
            'name' => 'Permission historique',
            'domain' => 'legacy',
            'is_sensitive' => false,
        ]);
        $role->permissions()->attach($permission);

        $user = User::factory()->create();
        $user->role()->associate($role);
        $user->save();

        $service = $this->app->make(AuthorizationService::class);

        $this->assertFalse($service->hasPermission($user, 'legacy.audit'));

        $this->expectException(AuthorizationException::class);

        $service->authorize($user, 'legacy.audit');
    }

    public function test_authorization_service_refuses_declared_permission_not_attached_to_user_role(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $user = User::factory()->create();
        $user->role()->associate(
            Role::query()->where('code', SystemRole::TechnicalAdmin->value)->firstOrFail(),
        );
        $user->save();

        $service = $this->app->make(AuthorizationService::class);

        $this->assertTrue($service->hasPermission($user, AuthorizationPermissions::ROLES_VIEW));
        $this->assertFalse($service->hasPermission($user, 'employees.view'));
        $this->assertFalse($service->hasPermission($user, 'unknown.permission'));

        $this->expectException(AuthorizationException::class);

        $service->authorize($user, 'employees.view');
    }

    public function test_employee_profile_has_only_personal_view_permission_without_global_access(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $user = User::factory()->create();
        $user->role()->associate(
            Role::query()->where('code', SystemRole::Employee->value)->firstOrFail(),
        );
        $user->save();

        $service = $this->app->make(AuthorizationService::class);

        $this->assertTrue($service->hasRole($user, SystemRole::Employee->value));
        $this->assertTrue($service->hasPermission($user, 'employees.self.view'));
        $this->assertFalse($service->hasPermission($user, 'employees.view'));
        $this->assertFalse($service->hasPermission($user, 'employees.bank-details.view'));
        $this->assertFalse($service->hasPermission($user, AuthorizationPermissions::ROLES_VIEW));
    }

    public function test_permission_model_rejects_domain_mismatch_on_persistence(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Permission incohérente',
            'domain' => 'vehicles',
            'is_sensitive' => false,
        ]);
    }

    public function test_permission_model_rejects_invalid_code_on_persistence(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Permission::query()->create([
            'code' => 'Employees.View',
            'name' => 'Permission invalide',
            'domain' => 'Employees',
            'is_sensitive' => false,
        ]);
    }

    public function test_permission_model_rejects_blank_name_on_persistence(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Permission::query()->create([
            'code' => 'employees.view',
            'name' => '   ',
            'domain' => 'employees',
            'is_sensitive' => false,
        ]);
    }
}
