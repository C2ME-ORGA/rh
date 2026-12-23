<?php

namespace Tests\Feature\Filament;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Filament\Resources\Permissions\Pages\ListPermissions;
use App\Shared\Authorization\Filament\Resources\Permissions\Pages\ViewPermission;
use App\Shared\Authorization\Filament\Resources\Permissions\PermissionResource;
use App\Shared\Authorization\Filament\Resources\Roles\Pages\ListRoles;
use App\Shared\Authorization\Filament\Resources\Roles\Pages\ViewRole;
use App\Shared\Authorization\Filament\Resources\Roles\RoleResource;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class AuthorizationResourcesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));
    }

    public function test_authorization_resources_are_registered_only_in_admin_panel(): void
    {
        $adminPanel = app(PanelRegistry::class)->get(PanelAccess::ADMIN);
        $employeePanel = app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE);

        $this->assertContains(RoleResource::class, $adminPanel->getResources());
        $this->assertContains(PermissionResource::class, $adminPanel->getResources());
        $this->assertNotContains(RoleResource::class, $employeePanel->getResources());
        $this->assertNotContains(PermissionResource::class, $employeePanel->getResources());

        $this->assertTrue(Route::has('filament.admin.resources.roles.index'));
        $this->assertTrue(Route::has('filament.admin.resources.roles.view'));
        $this->assertTrue(Route::has('filament.admin.resources.permissions.index'));
        $this->assertTrue(Route::has('filament.admin.resources.permissions.view'));
        $this->assertFalse(Route::has('filament.employee.resources.roles.index'));
        $this->assertFalse(Route::has('filament.employee.resources.roles.view'));
        $this->assertFalse(Route::has('filament.employee.resources.permissions.index'));
        $this->assertFalse(Route::has('filament.employee.resources.permissions.view'));
    }

    public function test_technical_admin_can_consult_roles_with_counts_and_historical_status(): void
    {
        $actor = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $this->makeUserWithRole(SystemRole::Employee, 'employee@example.test');
        $historical = $this->makeHistoricalRole();
        $legacy = $this->makeLegacyPermission();
        $historical->permissions()->attach($legacy);

        $technicalAdminRole = Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail();
        $employeeRole = Role::query()
            ->where('code', SystemRole::Employee->value)
            ->firstOrFail();

        $this->actingAs($actor)
            ->get(route('filament.admin.resources.roles.index'))
            ->assertOk()
            ->assertSee('Auditeur historique')
            ->assertSee('Historique / personnalisé');

        Livewire::test(ListRoles::class)
            ->assertCanSeeTableRecords([$technicalAdminRole, $employeeRole, $historical])
            ->assertTableColumnStateSet('users_count', 1, $technicalAdminRole)
            ->assertTableColumnStateSet('users_count', 1, $employeeRole)
            ->assertTableColumnStateSet('users_count', 0, $historical)
            ->assertTableColumnStateSet('permissions_count', $technicalAdminRole->permissions()->count(), $technicalAdminRole)
            ->assertTableColumnStateSet('permissions_count', 1, $historical)
            ->assertTableColumnFormattedStateSet('is_system', 'Système', $technicalAdminRole)
            ->assertTableColumnFormattedStateSet('is_system', 'Historique / personnalisé', $historical);
    }

    public function test_technical_admin_can_view_role_details_and_associated_permissions(): void
    {
        $actor = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $historical = $this->makeHistoricalRole();
        $legacy = $this->makeLegacyPermission();
        $historical->permissions()->attach($legacy);

        $this->actingAs($actor)
            ->get(route('filament.admin.resources.roles.view', ['record' => $historical->getKey()]))
            ->assertOk()
            ->assertSee('historical_auditor')
            ->assertSee('Auditeur historique')
            ->assertSee('Profil personnalisé hérité.')
            ->assertSee('Historique / personnalisé')
            ->assertSee('legacy.audit — Audit historique');

        Livewire::test(ViewRole::class, ['record' => $historical->getKey()])
            ->assertOk()
            ->assertSee('historical_auditor')
            ->assertSee('Auditeur historique')
            ->assertSee('legacy.audit — Audit historique')
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');
    }

    public function test_roles_consultation_requires_roles_view_permission(): void
    {
        $technicalAdminRole = Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail();
        $management = $this->makeUserWithRole(SystemRole::Management, 'manager@example.test');

        $this->actingAs($management);
        $this->get(route('filament.admin.resources.roles.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.roles.view', ['record' => $technicalAdminRole->getKey()]))
            ->assertForbidden();
        Livewire::test(ListRoles::class)->assertForbidden();
        Livewire::test(ViewRole::class, ['record' => $technicalAdminRole->getKey()])->assertForbidden();

        $technicalAdmin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $technicalAdminRole->permissions()->detach(
            Permission::query()->where('code', AuthorizationPermissions::ROLES_VIEW)->firstOrFail(),
        );

        $this->actingAs($technicalAdmin);
        $this->get(route('filament.admin.resources.roles.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.roles.view', ['record' => $technicalAdminRole->getKey()]))
            ->assertForbidden();
        $this->get(route('filament.admin.resources.permissions.index'))->assertOk();
    }

    public function test_role_resource_exposes_no_creation_modification_or_deletion(): void
    {
        $actor = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $role = Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail();

        $this->actingAs($actor);

        $this->assertTrue(RoleResource::canViewAny());
        $this->assertFalse(RoleResource::canCreate());
        $this->assertFalse(RoleResource::canEdit($role));
        $this->assertFalse(RoleResource::canDelete($role));
        $this->assertFalse(RoleResource::canDeleteAny());
        $this->assertFalse(Route::has('filament.admin.resources.roles.create'));
        $this->assertFalse(Route::has('filament.admin.resources.roles.edit'));

        Livewire::test(ListRoles::class)
            ->assertActionDoesNotExist('create')
            ->assertTableActionDoesNotExist('edit', null, $role)
            ->assertTableActionDoesNotExist('delete', null, $role);

        Livewire::test(ViewRole::class, ['record' => $role->getKey()])
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');
    }

    public function test_technical_admin_can_consult_permissions_with_declaration_status_and_historical_permission(): void
    {
        $actor = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $historical = $this->makeHistoricalRole();
        $legacy = $this->makeLegacyPermission();
        $historical->permissions()->attach($legacy);

        $declared = Permission::query()
            ->where('code', 'employees.deactivate')
            ->firstOrFail();

        $this->actingAs($actor)
            ->get(route('filament.admin.resources.permissions.index'))
            ->assertOk()
            ->assertSee('authorization.roles.view')
            ->assertSee('Déclarée');

        Livewire::test(ListPermissions::class)
            ->assertCanSeeTableRecords([$declared])
            ->assertTableColumnStateSet('declaration', 'Déclarée', $declared)
            ->assertTableColumnFormattedStateSet('is_sensitive', 'Non', $declared)
            ->searchTable('legacy.audit')
            ->assertCanSeeTableRecords([$legacy])
            ->assertCanNotSeeTableRecords([$declared])
            ->assertTableColumnStateSet('declaration', 'Non déclarée actuellement', $legacy)
            ->assertTableColumnFormattedStateSet('is_sensitive', 'Oui', $legacy)
            ->assertSee('Auditeur historique');
    }

    public function test_technical_admin_can_view_permission_details_and_associated_roles(): void
    {
        $actor = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $historical = $this->makeHistoricalRole();
        $legacy = $this->makeLegacyPermission();
        $historical->permissions()->attach($legacy);

        $declared = Permission::query()
            ->where('code', AuthorizationPermissions::ROLES_VIEW)
            ->firstOrFail();

        $this->actingAs($actor)
            ->get(route('filament.admin.resources.permissions.view', ['record' => $legacy->getKey()]))
            ->assertOk()
            ->assertSee('legacy.audit')
            ->assertSee('Audit historique')
            ->assertSee('legacy')
            ->assertSee('Permission héritée conservée.')
            ->assertSee('Non déclarée actuellement')
            ->assertSee('historical_auditor — Auditeur historique');

        Livewire::test(ViewPermission::class, ['record' => $legacy->getKey()])
            ->assertOk()
            ->assertSee('legacy.audit')
            ->assertSee('Audit historique')
            ->assertSee('Non déclarée actuellement')
            ->assertSee('historical_auditor — Auditeur historique')
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');

        Livewire::test(ViewPermission::class, ['record' => $declared->getKey()])
            ->assertSee('Déclarée');
    }

    public function test_permissions_consultation_requires_permissions_view_permission(): void
    {
        $technicalAdminRole = Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail();
        $declared = Permission::query()
            ->where('code', AuthorizationPermissions::ROLES_VIEW)
            ->firstOrFail();
        $management = $this->makeUserWithRole(SystemRole::Management, 'manager@example.test');

        $this->actingAs($management);
        $this->get(route('filament.admin.resources.permissions.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.permissions.view', ['record' => $declared->getKey()]))
            ->assertForbidden();
        Livewire::test(ListPermissions::class)->assertForbidden();
        Livewire::test(ViewPermission::class, ['record' => $declared->getKey()])->assertForbidden();

        $technicalAdmin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $technicalAdminRole->permissions()->detach(
            Permission::query()->where('code', AuthorizationPermissions::PERMISSIONS_VIEW)->firstOrFail(),
        );

        $this->actingAs($technicalAdmin);
        $this->get(route('filament.admin.resources.permissions.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.permissions.view', ['record' => $declared->getKey()]))
            ->assertForbidden();
        $this->get(route('filament.admin.resources.roles.index'))->assertOk();
    }

    public function test_permission_resource_exposes_no_crud_and_does_not_modify_role_permissions(): void
    {
        $actor = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $permission = Permission::query()
            ->where('code', AuthorizationPermissions::ROLES_VIEW)
            ->firstOrFail();
        $pivotBefore = DB::table('role_permissions')
            ->orderBy('role_id')
            ->orderBy('permission_id')
            ->get()
            ->all();

        $this->actingAs($actor);

        $this->assertTrue(PermissionResource::canViewAny());
        $this->assertFalse(PermissionResource::canCreate());
        $this->assertFalse(PermissionResource::canEdit($permission));
        $this->assertFalse(PermissionResource::canDelete($permission));
        $this->assertFalse(PermissionResource::canDeleteAny());
        $this->assertFalse(Route::has('filament.admin.resources.permissions.create'));
        $this->assertFalse(Route::has('filament.admin.resources.permissions.edit'));

        Livewire::test(ListPermissions::class)
            ->assertActionDoesNotExist('create')
            ->assertTableActionDoesNotExist('edit', null, $permission)
            ->assertTableActionDoesNotExist('delete', null, $permission);

        Livewire::test(ViewPermission::class, ['record' => $permission->getKey()])
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');

        $pivotAfter = DB::table('role_permissions')
            ->orderBy('role_id')
            ->orderBy('permission_id')
            ->get()
            ->all();

        $this->assertEquals($pivotBefore, $pivotAfter);
    }

    public function test_guests_and_employee_profile_are_denied_authorization_resources(): void
    {
        $this->get(route('filament.admin.resources.roles.index'))
            ->assertRedirect(route('filament.admin.auth.login'));
        $this->get(route('filament.admin.resources.permissions.index'))
            ->assertRedirect(route('filament.admin.auth.login'));

        $employee = $this->makeUserWithRole(SystemRole::Employee, 'employee@example.test');

        $this->actingAs($employee);
        $this->get(route('filament.admin.resources.roles.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.permissions.index'))->assertForbidden();
        Livewire::test(ListRoles::class)->assertForbidden();
        Livewire::test(ListPermissions::class)->assertForbidden();
    }

    private function makeUserWithRole(SystemRole $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }

    private function makeHistoricalRole(): Role
    {
        return Role::query()->create([
            'code' => 'historical_auditor',
            'name' => 'Auditeur historique',
            'description' => 'Profil personnalisé hérité.',
            'is_system' => false,
        ]);
    }

    private function makeLegacyPermission(): Permission
    {
        return Permission::query()->create([
            'code' => 'legacy.audit',
            'name' => 'Audit historique',
            'description' => 'Permission héritée conservée.',
            'domain' => 'legacy',
            'is_sensitive' => true,
        ]);
    }
}
