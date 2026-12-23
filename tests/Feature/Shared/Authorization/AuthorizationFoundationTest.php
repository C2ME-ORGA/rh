<?php

namespace Tests\Feature\Shared\Authorization;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Contracts\PermissionRegistrar;
use App\Shared\Authorization\Data\PermissionDefinition;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Providers\AuthorizationServiceProvider;
use App\Shared\Authorization\Services\EloquentAuthorizationService;
use App\Shared\Authorization\Services\PermissionRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class AuthorizationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorization_provider_is_registered_once_in_the_application(): void
    {
        $configuredProviders = require base_path('bootstrap/providers.php');
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        $this->assertSame(
            1,
            count(array_keys($configuredProviders, AuthorizationServiceProvider::class, true)),
        );
        $this->assertContains(AuthorizationServiceProvider::class, $loadedProviders);
        $this->assertSame(
            1,
            count(array_keys($loadedProviders, AuthorizationServiceProvider::class, true)),
        );
    }

    public function test_authorization_contracts_resolve_to_singleton_implementations(): void
    {
        $authorization = $this->app->make(AuthorizationService::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        $registry = $this->app->make(PermissionRegistry::class);

        $this->assertInstanceOf(EloquentAuthorizationService::class, $authorization);
        $this->assertSame($authorization, $this->app->make(AuthorizationService::class));
        $this->assertInstanceOf(PermissionRegistry::class, $registrar);
        $this->assertSame($registrar, $this->app->make(PermissionRegistrar::class));
        $this->assertSame($registry, $registrar);
    }

    public function test_authorization_migrations_create_expected_tables_and_columns(): void
    {
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertTrue(Schema::hasColumns('roles', [
            'id',
            'code',
            'name',
            'description',
            'is_system',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasTable('permissions'));
        $this->assertTrue(Schema::hasColumns('permissions', [
            'id',
            'code',
            'name',
            'description',
            'domain',
            'is_sensitive',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasTable('role_permissions'));
        $this->assertTrue(Schema::hasColumns('role_permissions', [
            'role_id',
            'permission_id',
        ]));

        $this->assertTrue(Schema::hasColumn('users', 'role_id'));
    }

    public function test_role_and_permission_relations_persist_and_use_pivot_table(): void
    {
        $role = Role::query()->create([
            'code' => 'technical_admin',
            'name' => 'Administrateur technique',
            'description' => 'Profil technique.',
            'is_system' => true,
        ]);

        $permission = Permission::query()->create([
            'code' => 'authorization.roles.view',
            'name' => 'Consulter les profils',
            'description' => 'Accès en lecture aux profils.',
            'domain' => 'authorization',
            'is_sensitive' => true,
        ]);

        $role->permissions()->attach($permission);

        $user = User::factory()->create();
        $user->role()->associate($role);
        $user->save();

        $this->assertTrue($user->role()->firstOrFail()->is($role));
        $this->assertTrue($role->users()->firstOrFail()->is($user));
        $this->assertTrue($role->permissions()->firstOrFail()->is($permission));
        $this->assertTrue($permission->roles()->firstOrFail()->is($role));
        $this->assertTrue($role->is_system);
        $this->assertTrue($permission->is_sensitive);
        $this->assertDatabaseHas('role_permissions', [
            'role_id' => $role->getKey(),
            'permission_id' => $permission->getKey(),
        ]);
    }

    public function test_role_code_is_unique(): void
    {
        Role::query()->create(['code' => 'management', 'name' => 'Direction']);

        $this->expectException(QueryException::class);

        Role::query()->create(['code' => 'management', 'name' => 'Autre direction']);
    }

    public function test_permission_code_is_unique(): void
    {
        Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Consulter les salariés',
            'domain' => 'employees',
        ]);

        $this->expectException(QueryException::class);

        Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Autre consultation',
            'domain' => 'employees',
        ]);
    }

    public function test_role_permission_pair_is_unique(): void
    {
        $role = Role::query()->create(['code' => 'management', 'name' => 'Direction']);
        $permission = Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Consulter les salariés',
            'domain' => 'employees',
        ]);

        $role->permissions()->attach($permission);

        $this->expectException(QueryException::class);

        $role->permissions()->attach($permission);
    }

    public function test_deleting_role_clears_user_assignment_without_deleting_user(): void
    {
        $role = Role::query()->create(['code' => 'management', 'name' => 'Direction']);
        $user = User::factory()->create();
        $user->role()->associate($role);
        $user->save();

        $role->delete();

        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'role_id' => null,
        ]);
    }

    public function test_deleting_role_or_permission_removes_pivot_rows(): void
    {
        $role = Role::query()->create(['code' => 'management', 'name' => 'Direction']);
        $permission = Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Consulter les salariés',
            'domain' => 'employees',
        ]);
        $role->permissions()->attach($permission);

        $permission->delete();

        $this->assertDatabaseCount('role_permissions', 0);

        $secondPermission = Permission::query()->create([
            'code' => 'employees.create',
            'name' => 'Créer un salarié',
            'domain' => 'employees',
        ]);
        $role->permissions()->attach($secondPermission);

        $role->delete();

        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_user_role_id_cannot_be_assigned_through_mass_assignment(): void
    {
        $role = Role::query()->create(['code' => 'technical_admin', 'name' => 'Administrateur technique']);

        $user = User::query()->create([
            'name' => 'Tentative',
            'email' => 'tentative@example.test',
            'password' => 'password',
            'role_id' => $role->getKey(),
        ]);

        $this->assertNull($user->fresh()?->role_id);
    }

    public function test_authorization_service_denies_by_default_for_user_without_role(): void
    {
        $user = User::factory()->create();
        $service = $this->app->make(AuthorizationService::class);

        $this->assertFalse($service->hasRole($user, 'management'));
        $this->assertFalse($service->hasPermission($user, 'employees.view'));

        $this->expectException(AuthorizationException::class);

        $service->authorize($user, 'employees.view');
    }

    public function test_authorization_service_grants_only_permissions_attached_to_user_role(): void
    {
        $role = Role::query()->create(['code' => 'management', 'name' => 'Direction']);
        $permission = Permission::query()->create([
            'code' => 'employees.view',
            'name' => 'Consulter les salariés',
            'domain' => 'employees',
        ]);
        $role->permissions()->attach($permission);

        $user = User::factory()->create();
        $user->role()->associate($role);
        $user->save();

        $service = $this->app->make(AuthorizationService::class);

        $this->assertTrue($service->hasRole($user, 'management'));
        $this->assertFalse($service->hasRole($user, 'technical_admin'));
        $this->assertTrue($service->hasPermission($user, 'employees.view'));
        $this->assertFalse($service->hasPermission($user, 'employees.update'));
        $this->assertFalse($service->hasPermission($user, 'EMPLOYEES.VIEW'));
        $service->authorize($user, 'employees.view');

        $role->permissions()->detach($permission);

        $this->assertFalse($service->hasPermission($user, 'employees.view'));
    }

    public function test_permission_registry_collects_unique_domain_declarations(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);

        $registry->register(
            new PermissionDefinition('catalog.view', 'Consulter le catalogue', 'catalog'),
            new PermissionDefinition(
                code: 'catalog.bank-details.view',
                name: 'Consulter les coordonnées bancaires du catalogue',
                domain: 'catalog',
                isSensitive: true,
            ),
        );

        $this->assertTrue($registry->find('catalog.view') instanceof PermissionDefinition);
        $this->assertSame(
            'catalog.bank-details.view',
            $registry->find('catalog.bank-details.view')?->code,
        );

        $this->expectException(LogicException::class);

        $registry->register(
            new PermissionDefinition('catalog.view', 'Doublon', 'catalog'),
        );
    }

    public function test_permission_registry_registration_is_atomic_for_duplicates_in_same_call(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $countBefore = count($registry->all());

        try {
            $registry->register(
                new PermissionDefinition('catalog.view', 'Consulter le catalogue', 'catalog'),
                new PermissionDefinition('catalog.view', 'Doublon', 'catalog'),
            );

            $this->fail('Un doublon dans le même appel doit être refusé.');
        } catch (LogicException) {
            // Comportement attendu.
        }

        $this->assertCount($countBefore, $registry->all());
        $this->assertNull($registry->find('catalog.view'));
    }

    public function test_invalid_role_reference_is_rejected_by_database_constraint(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['role_id' => 999999]);
    }
}
