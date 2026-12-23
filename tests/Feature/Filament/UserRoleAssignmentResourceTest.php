<?php

namespace Tests\Feature\Filament;

use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ListUserRoleAssignments;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ViewUserRoleAssignment;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\UserRoleAssignmentResource;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use App\Support\Filament\PanelAccess;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Feature\Employees\EmployeeTestCase;

class UserRoleAssignmentResourceTest extends EmployeeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));
    }

    public function test_user_role_assignment_resource_is_registered_only_in_admin_panel(): void
    {
        $adminPanel = app(PanelRegistry::class)->get(PanelAccess::ADMIN);
        $employeePanel = app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE);

        $this->assertContains(UserRoleAssignmentResource::class, $adminPanel->getResources());
        $this->assertNotContains(UserRoleAssignmentResource::class, $employeePanel->getResources());

        $this->assertTrue(Route::has('filament.admin.resources.user-role-assignments.index'));
        $this->assertTrue(Route::has('filament.admin.resources.user-role-assignments.view'));
        $this->assertFalse(Route::has('filament.employee.resources.user-role-assignments.index'));
        $this->assertFalse(Route::has('filament.employee.resources.user-role-assignments.view'));
    }

    public function test_technical_admin_can_consult_users_roles_employee_links_and_historical_profiles(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $manager = $this->makeUser('manager@example.test', SystemRole::Management);
        $withoutRole = User::factory()->create([
            'name' => 'Compte Sans Profil',
            'email' => 'sans-profil@example.test',
        ]);
        $historicalRole = $this->makeHistoricalRole();
        $historicalUser = User::factory()->create([
            'name' => 'Compte Historique',
            'email' => 'historique@example.test',
        ]);
        $historicalUser->role()->associate($historicalRole);
        $historicalUser->save();

        $employeeUser = User::factory()->create([
            'name' => 'Compte Salarié',
            'email' => 'salarie@example.test',
        ]);
        $this->assignSystemRole($employeeUser, SystemRole::Employee);
        $employee = $this->createEmployeeAs($manager, [
            'birth_name' => 'Martin',
            'first_names' => 'Alice',
            'personal_email' => 'alice.martin@example.test',
        ]);
        $employee = app(EmployeeAccountManager::class)->attach($employee, $employeeUser, $manager);

        $this->actingAs($actor)
            ->get(route('filament.admin.resources.user-role-assignments.index'))
            ->assertOk()
            ->assertSee('Compte Sans Profil')
            ->assertSee('Aucun profil attribué')
            ->assertSee('Auditeur historique')
            ->assertSee('Historique / personnalisé')
            ->assertSee('Alice')
            ->assertSee($employee->employee_number)
            ->assertDontSee('Statut du compte');

        Livewire::test(ListUserRoleAssignments::class)
            ->assertCanSeeTableRecords([$actor, $manager, $withoutRole, $historicalUser, $employeeUser])
            ->assertTableColumnStateSet('role_display', 'Administrateur technique (technical_admin)', $actor)
            ->assertTableColumnStateSet('role_display', 'Aucun profil attribué', $withoutRole)
            ->assertTableColumnStateSet('role_display', 'Auditeur historique (historical_auditor)', $historicalUser)
            ->assertTableColumnStateSet('role_type', 'Système', $actor)
            ->assertTableColumnStateSet('role_type', 'Aucun profil', $withoutRole)
            ->assertTableColumnStateSet('role_type', 'Historique / personnalisé', $historicalUser)
            ->assertTableColumnStateSet('employee.first_names', 'Alice', $employeeUser)
            ->assertTableColumnStateSet('employee.employee_number', $employee->employee_number, $employeeUser)
            ->assertTableColumnDoesNotExist('status')
            ->assertTableColumnDoesNotExist('is_active')
            ->assertTableColumnDoesNotExist('disabled_at');
    }

    public function test_technical_admin_can_view_assignment_details_without_inventing_account_status(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $manager = $this->makeUser('manager@example.test', SystemRole::Management);
        $withoutRole = User::factory()->create([
            'name' => 'Compte Sans Profil',
            'email' => 'sans-profil@example.test',
        ]);
        $historicalRole = $this->makeHistoricalRole();
        $historicalUser = User::factory()->create([
            'name' => 'Compte Historique',
            'email' => 'historique@example.test',
        ]);
        $historicalUser->role()->associate($historicalRole);
        $historicalUser->save();

        $employeeUser = User::factory()->create([
            'name' => 'Compte Salarié',
            'email' => 'salarie@example.test',
        ]);
        $this->assignSystemRole($employeeUser, SystemRole::Employee);
        $employee = $this->createEmployeeAs($manager, [
            'birth_name' => 'Martin',
            'first_names' => 'Alice',
            'personal_email' => 'alice.martin@example.test',
        ]);
        $employee = app(EmployeeAccountManager::class)->attach($employee, $employeeUser, $manager);

        $this->actingAs($actor)
            ->get(route('filament.admin.resources.user-role-assignments.view', [
                'record' => $historicalUser->getKey(),
            ]))
            ->assertOk()
            ->assertSee('Compte Historique')
            ->assertSee('historique@example.test')
            ->assertSee('Auditeur historique (historical_auditor)')
            ->assertSee('Historique / personnalisé')
            ->assertSee('Non disponible')
            ->assertSee('Aucun dossier salarié')
            ->assertDontSee('Statut du compte');

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $employeeUser->getKey()])
            ->assertOk()
            ->assertSee('Compte Salarié')
            ->assertSee('salarie@example.test')
            ->assertSee('Alice')
            ->assertSee('Salarié (employee)')
            ->assertSee((string) $employee->employee_number)
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $withoutRole->getKey()])
            ->assertOk()
            ->assertSee('Aucun profil attribué')
            ->assertSee('Aucun profil')
            ->assertSee('Aucun dossier salarié');
    }

    public function test_assignments_consultation_requires_assignments_manage_permission(): void
    {
        $target = User::factory()->create([
            'name' => 'Compte Cible',
            'email' => 'cible@example.test',
        ]);
        $managementRole = Role::query()
            ->where('code', SystemRole::Management->value)
            ->firstOrFail();
        $managementRole->permissions()->syncWithoutDetaching(
            Permission::query()
                ->whereIn('code', [
                    AuthorizationPermissions::ROLES_VIEW,
                    AuthorizationPermissions::PERMISSIONS_VIEW,
                ])
                ->pluck('id'),
        );
        $manager = $this->makeUser('manager@example.test', SystemRole::Management);

        $this->actingAs($manager);
        $this->get(route('filament.admin.resources.roles.index'))->assertOk();
        $this->get(route('filament.admin.resources.permissions.index'))->assertOk();
        $this->get(route('filament.admin.resources.user-role-assignments.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.user-role-assignments.view', [
            'record' => $target->getKey(),
        ]))->assertForbidden();
        Livewire::test(ListUserRoleAssignments::class)->assertForbidden();
        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])->assertForbidden();

        $technicalAdminRole = Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail();
        $technicalAdminRole->permissions()->detach(
            Permission::query()
                ->where('code', AuthorizationPermissions::ASSIGNMENTS_MANAGE)
                ->firstOrFail(),
        );
        $technicalAdmin = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);

        $this->flushSession();
        $this->actingAs($technicalAdmin);
        $this->get(route('filament.admin.resources.user-role-assignments.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.user-role-assignments.view', [
            'record' => $target->getKey(),
        ]))->assertForbidden();
        Livewire::test(ListUserRoleAssignments::class)->assertForbidden();
    }

    public function test_guests_and_employee_profile_are_denied_assignments_consultation(): void
    {
        $target = User::factory()->create();

        $this->get(route('filament.admin.resources.user-role-assignments.index'))
            ->assertRedirect(route('filament.admin.auth.login'));

        $employee = $this->makeUser('employee@example.test', SystemRole::Employee);

        $this->actingAs($employee);
        $this->get(route('filament.admin.resources.user-role-assignments.index'))->assertForbidden();
        $this->get(route('filament.admin.resources.user-role-assignments.view', [
            'record' => $target->getKey(),
        ]))->assertForbidden();
        Livewire::test(ListUserRoleAssignments::class)->assertForbidden();
        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])->assertForbidden();
    }

    public function test_assignment_resource_has_no_crud_or_direct_mutation_and_never_writes_users_role_id(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUser('target@example.test', SystemRole::Employee);
        $before = DB::table('users')
            ->orderBy('id')
            ->pluck('role_id', 'id')
            ->all();

        $this->actingAs($actor);

        $this->assertTrue(UserRoleAssignmentResource::canViewAny());
        $this->assertFalse(UserRoleAssignmentResource::canCreate());
        $this->assertFalse(UserRoleAssignmentResource::canEdit($target));
        $this->assertFalse(UserRoleAssignmentResource::canDelete($target));
        $this->assertFalse(UserRoleAssignmentResource::canDeleteAny());
        $this->assertFalse(Route::has('filament.admin.resources.user-role-assignments.create'));
        $this->assertFalse(Route::has('filament.admin.resources.user-role-assignments.edit'));

        Livewire::test(ListUserRoleAssignments::class)
            ->assertActionDoesNotExist('create')
            ->assertTableActionDoesNotExist('edit', null, $target)
            ->assertTableActionDoesNotExist('delete', null, $target);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete');

        $after = DB::table('users')
            ->orderBy('id')
            ->pluck('role_id', 'id')
            ->all();

        $this->assertSame($before, $after);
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
}
