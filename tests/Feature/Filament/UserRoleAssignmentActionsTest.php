<?php

namespace Tests\Feature\Filament;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ListUserRoleAssignments;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ViewUserRoleAssignment;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use App\Support\Filament\PanelAccess;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Employees\EmployeeTestCase;

class UserRoleAssignmentActionsTest extends EmployeeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));
    }

    public function test_actions_are_visible_only_for_eligible_targets_and_never_on_own_account(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $withoutRole = $this->makeUserWithoutRole('sans-profil@example.test');
        $withRole = $this->makeUser('employee@example.test', SystemRole::Employee);

        $this->actingAs($actor);

        Livewire::test(ListUserRoleAssignments::class)
            ->assertActionVisible(TestAction::make('assign')->table($withoutRole))
            ->assertActionHidden(TestAction::make('assign')->table($withRole))
            ->assertActionHidden(TestAction::make('assign')->table($actor))
            ->assertActionVisible(TestAction::make('change')->table($withRole))
            ->assertActionHidden(TestAction::make('change')->table($withoutRole))
            ->assertActionHidden(TestAction::make('change')->table($actor))
            ->assertActionVisible(TestAction::make('remove')->table($withRole))
            ->assertActionHidden(TestAction::make('remove')->table($withoutRole))
            ->assertActionHidden(TestAction::make('remove')->table($actor))
            ->assertActionHasLabel(TestAction::make('assign')->table($withoutRole), 'Attribuer')
            ->assertActionHasLabel(TestAction::make('change')->table($withRole), 'Changer')
            ->assertActionHasLabel(TestAction::make('remove')->table($withRole), 'Retirer');

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $withoutRole->getKey()])
            ->assertActionVisible('assign')
            ->assertActionHidden('change')
            ->assertActionHidden('remove');

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $withRole->getKey()])
            ->assertActionHidden('assign')
            ->assertActionVisible('change')
            ->assertActionVisible('remove');

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $actor->getKey()])
            ->assertActionHidden('assign')
            ->assertActionHidden('change')
            ->assertActionHidden('remove');
    }

    public function test_unauthorized_user_cannot_access_actions_or_invoke_them_through_livewire(): void
    {
        $manager = $this->makeUser('manager@example.test', SystemRole::Management);
        $target = $this->makeUserWithoutRole('target@example.test');
        $targetWithRole = $this->makeUser('employee-target@example.test', SystemRole::Employee);

        $this->actingAs($manager);

        $this->assertFalse(Gate::forUser($manager)->allows('removeRole', $targetWithRole));
        Livewire::test(ListUserRoleAssignments::class)->assertForbidden();
        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->assertForbidden();

        $this->assertNull($target->fresh()?->role_id);
        $this->assertSame($this->roleId(SystemRole::Employee), $targetWithRole->fresh()?->role_id);
    }

    public function test_assign_action_assigns_role_only_after_confirmation_and_refreshes_table(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUserWithoutRole('target@example.test');

        $this->actingAs($actor);

        $component = Livewire::test(ListUserRoleAssignments::class)
            ->mountAction(TestAction::make('assign')->table($target))
            ->assertMountedActionModalSee('Sélectionnez le profil à attribuer à')
            ->assertMountedActionModalSee($target->name)
            ->assertMountedActionModalSee($target->email)
            ->fillForm(['role' => SystemRole::Employee->value])
            ->assertMountedActionModalSee('Salarié')
            ->assertMountedActionModalSee('Confirmer l’attribution');

        $this->assertNull($target->fresh()?->role_id);

        $component
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Profil attribué')
            ->assertTableColumnStateSet('role_display', 'Salarié (employee)', $target);

        $this->assertSame($this->roleId(SystemRole::Employee), $target->fresh()?->role_id);
    }

    public function test_assign_action_from_view_page_can_grant_technical_admin_to_another_user(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUserWithoutRole('target@example.test');

        $this->actingAs($actor);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->callAction('assign', ['role' => SystemRole::TechnicalAdmin->value])
            ->assertHasNoFormErrors()
            ->assertNotified('Profil attribué')
            ->assertSee('Administrateur technique (technical_admin)');

        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $target->fresh()?->role_id);
        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $actor->fresh()?->role_id);
    }

    public function test_assign_action_refuses_target_with_existing_profile_without_overwriting_it(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $withRole = $this->makeUser('employee@example.test', SystemRole::Employee);
        $staleTarget = $this->makeUserWithoutRole('stale@example.test');

        $this->actingAs($actor);

        Livewire::test(ListUserRoleAssignments::class)
            ->assertActionHidden(TestAction::make('assign')->table($withRole));

        $component = Livewire::test(ViewUserRoleAssignment::class, ['record' => $staleTarget->getKey()])
            ->mountAction('assign')
            ->fillForm(['role' => SystemRole::Management->value]);

        DB::table('users')
            ->where('id', $staleTarget->getKey())
            ->update(['role_id' => $this->roleId(SystemRole::Employee)]);

        $component
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotNotified('Profil attribué');

        $this->assertSame($this->roleId(SystemRole::Employee), $staleTarget->fresh()?->role_id);
        $this->assertSame($this->roleId(SystemRole::Employee), $withRole->fresh()?->role_id);
    }

    public function test_role_selection_rejects_historical_and_unknown_roles_for_assign_and_change(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $withoutRole = $this->makeUserWithoutRole('sans-profil@example.test');
        $withRole = $this->makeUser('employee@example.test', SystemRole::Employee);
        Role::query()->create([
            'code' => 'historical_auditor',
            'name' => 'Auditeur historique',
            'description' => 'Profil personnalisé hérité.',
            'is_system' => false,
        ]);

        $this->actingAs($actor);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $withoutRole->getKey()])
            ->mountAction('assign')
            ->assertMountedActionModalDontSee('Auditeur historique')
            ->fillForm(['role' => 'historical_auditor'])
            ->callMountedAction()
            ->assertHasFormErrors(['role'])
            ->assertNotNotified('Profil attribué');

        $this->assertNull($withoutRole->fresh()?->role_id);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $withRole->getKey()])
            ->mountAction('change')
            ->fillForm(['role' => 'unknown_profile'])
            ->callMountedAction()
            ->assertHasFormErrors(['role'])
            ->assertNotNotified('Profil modifié');

        $this->assertSame($this->roleId(SystemRole::Employee), $withRole->fresh()?->role_id);
    }

    public function test_change_action_changes_role_only_after_confirmation_and_refreshes_table(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUser('employee@example.test', SystemRole::Employee);

        $this->actingAs($actor);

        $component = Livewire::test(ListUserRoleAssignments::class)
            ->mountAction(TestAction::make('change')->table($target))
            ->assertMountedActionModalSee('Le profil actuel de')
            ->assertMountedActionModalSee('Salarié (employee) — Système')
            ->fillForm(['role' => SystemRole::Management->value])
            ->assertMountedActionModalSee('Direction')
            ->assertMountedActionModalSee('Confirmer le changement');

        $this->assertSame($this->roleId(SystemRole::Employee), $target->fresh()?->role_id);

        $component
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Profil modifié')
            ->assertTableColumnStateSet('role_display', 'Direction (management)', $target);

        $this->assertSame($this->roleId(SystemRole::Management), $target->fresh()?->role_id);
    }

    public function test_self_modification_and_removal_actions_are_refused_without_writing_role_id(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $technicalAdminRoleId = $this->roleId(SystemRole::TechnicalAdmin);

        $this->actingAs($actor);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $actor->getKey()])
            ->assertActionHidden('assign')
            ->assertActionHidden('change')
            ->assertActionHidden('remove');

        $this->assertFalse(Gate::forUser($actor)->allows('assignRole', $actor));
        $this->assertFalse(Gate::forUser($actor)->allows('changeRole', $actor));
        $this->assertFalse(Gate::forUser($actor)->allows('removeRole', $actor));
        $this->assertSame($technicalAdminRoleId, $actor->fresh()?->role_id);
    }

    public function test_last_technical_admin_cannot_be_changed_through_filament(): void
    {
        $this->grantAssignmentsManagePermissionToManagementRole();
        $actor = $this->makeUser('manager@example.test', SystemRole::Management);
        $target = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $technicalAdminRoleId = $this->roleId(SystemRole::TechnicalAdmin);

        $this->actingAs($actor);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->callAction('change', ['role' => SystemRole::Management->value])
            ->assertHasNoFormErrors()
            ->assertNotified('Changement impossible');

        $this->assertSame($technicalAdminRoleId, $target->fresh()?->role_id);
    }

    public function test_remove_action_requires_enhanced_confirmation_and_refreshes_table(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUser('employee@example.test', SystemRole::Employee);
        $targetId = $target->getKey();
        $employeeRoleId = $this->roleId(SystemRole::Employee);
        $usersBefore = User::query()->count();

        $this->actingAs($actor);

        $component = Livewire::test(ListUserRoleAssignments::class)
            ->mountAction(TestAction::make('remove')->table($target))
            ->assertMountedActionModalSee('Retirer le profil')
            ->assertMountedActionModalSee($target->name)
            ->assertMountedActionModalSee($target->email)
            ->assertMountedActionModalSee('Salarié (employee) — Système')
            ->assertMountedActionModalSee('perdra immédiatement les droits associés à ce profil lors de ses prochaines requêtes authentifiées')
            ->assertMountedActionModalSee('Aucune révocation globale de session n’est effectuée.')
            ->assertMountedActionModalSee('Confirmer le retrait du profil');

        $this->assertSame($employeeRoleId, $target->fresh()?->role_id);

        $component
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Profil retiré')
            ->assertTableColumnStateSet('role_display', 'Aucun profil attribué', $target);

        $fresh = $target->fresh();

        $this->assertNotNull($fresh);
        $this->assertNull($fresh->role_id);
        $this->assertSame('employee@example.test', $fresh->email);
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertTrue(User::query()->whereKey($targetId)->exists());
    }

    public function test_remove_action_from_view_page_refreshes_profile_and_preserves_user_account(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUser('employee@example.test', SystemRole::Employee);
        $targetId = $target->getKey();
        $usersBefore = User::query()->count();

        $this->actingAs($actor);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->assertSee('Salarié (employee)')
            ->callAction('remove')
            ->assertHasNoFormErrors()
            ->assertNotified('Profil retiré')
            ->assertSee('Aucun profil attribué');

        $this->assertNull($target->fresh()?->role_id);
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertTrue(User::query()->whereKey($targetId)->exists());
    }

    public function test_last_technical_admin_cannot_be_removed_through_filament(): void
    {
        $this->grantAssignmentsManagePermissionToManagementRole();
        $actor = $this->makeUser('manager@example.test', SystemRole::Management);
        $target = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $technicalAdminRoleId = $this->roleId(SystemRole::TechnicalAdmin);

        $this->actingAs($actor);

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->callAction('remove')
            ->assertHasNoFormErrors()
            ->assertNotified('Retrait impossible');

        $this->assertSame($technicalAdminRoleId, $target->fresh()?->role_id);
    }

    public function test_remove_action_refuses_profile_already_removed_concurrently_without_success(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUser('employee@example.test', SystemRole::Employee);

        $this->actingAs($actor);

        $component = Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->mountAction('remove');

        DB::table('users')
            ->where('id', $target->getKey())
            ->update(['role_id' => null]);

        $component
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotNotified('Profil retiré');

        $this->assertNull($target->fresh()?->role_id);
        $this->assertTrue(User::query()->whereKey($target->getKey())->exists());
    }

    public function test_missing_system_role_is_reported_as_notification_and_preserves_state(): void
    {
        $actor = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);
        $target = $this->makeUserWithoutRole('target@example.test');

        $this->actingAs($actor);

        DB::table('roles')
            ->where('code', SystemRole::Employee->value)
            ->delete();

        Livewire::test(ViewUserRoleAssignment::class, ['record' => $target->getKey()])
            ->callAction('assign', ['role' => SystemRole::Employee->value])
            ->assertHasNoFormErrors()
            ->assertNotified('Attribution impossible');

        $this->assertNull($target->fresh()?->role_id);
    }

    private function makeUserWithoutRole(string $email): User
    {
        return User::factory()->create([
            'name' => 'Compte Sans Profil',
            'email' => $email,
        ]);
    }

    private function grantAssignmentsManagePermissionToManagementRole(): void
    {
        $managementRole = Role::query()
            ->where('code', SystemRole::Management->value)
            ->firstOrFail();
        $managementRole->permissions()->syncWithoutDetaching(
            Permission::query()
                ->where('code', AuthorizationPermissions::ASSIGNMENTS_MANAGE)
                ->pluck('id'),
        );
    }

    private function roleId(SystemRole $role): int
    {
        return (int) Role::query()
            ->where('code', $role->value)
            ->firstOrFail()
            ->getKey();
    }
}
