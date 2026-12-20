<?php

namespace Tests\Feature\Filament;

use App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Feature\Employees\EmployeeTestCase;

class EmployeeProfilePageTest extends EmployeeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('employee'));
    }

    public function test_employee_sees_only_own_record_and_no_bank_details_even_with_manipulated_query(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, [
            'birth_name' => 'Alpha',
            'first_names' => 'Alice',
            'personal_email' => 'alice@example.test',
        ]);
        $employeeB = $this->createEmployeeAs($manager, [
            'birth_name' => 'Beta',
            'first_names' => 'Bob',
            'personal_email' => 'bob@example.test',
        ]);
        $userA = $this->linkEmployeeUser($employeeA, 'employee-a@example.test', $manager);
        $this->linkEmployeeUser($employeeB, 'employee-b@example.test', $manager);

        $employeeA->bankDetails()->create([
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ]);
        $employeeB->bankDetails()->create([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);

        $this->actingAs($userA)
            ->get('/employee/mon-dossier?record='.$employeeB->getKey().'&employee_id='.$employeeB->getKey())
            ->assertOk()
            ->assertSee('0001')
            ->assertSee('Alpha')
            ->assertSee('alice@example.test')
            ->assertDontSee('0002')
            ->assertDontSee('Beta')
            ->assertDontSee('bob@example.test')
            ->assertDontSee('FR7630006000011234567890189')
            ->assertDontSee('AGRIFRPP')
            ->assertDontSee('DE89370400440532013000')
            ->assertDontSee('COBADEFFXXX');
    }

    public function test_employee_without_associated_record_sees_explicit_empty_state(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager, [
            'birth_name' => 'SecretManagerRecord',
            'personal_email' => 'secret@example.test',
        ]);
        $unlinkedEmployee = $this->makeUser('unlinked@example.test', SystemRole::Employee);

        $this->actingAs($unlinkedEmployee)
            ->get('/employee/mon-dossier')
            ->assertOk()
            ->assertSee('Aucun dossier salarié n’est associé à votre compte.')
            ->assertDontSee($employee->employee_number)
            ->assertDontSee('SecretManagerRecord')
            ->assertDontSee('secret@example.test');
    }

    public function test_employee_without_self_permission_is_forbidden_from_profile_page(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $user = $this->linkEmployeeUser($employee, 'employee@example.test', $manager);
        $employeeRole = Role::query()->where('code', SystemRole::Employee->value)->firstOrFail();
        $selfPermission = Permission::query()->where('code', 'employees.self.view')->firstOrFail();
        $employeeRole->permissions()->detach($selfPermission);

        $this->actingAs($user)
            ->get('/employee/mon-dossier')
            ->assertForbidden();
    }

    public function test_non_employee_profiles_and_guests_cannot_access_employee_profile_page(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $this->createEmployeeAs($manager);
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $noProfile = $this->makeUser('no-profile@example.test');
        $unknownRole = Role::query()->create([
            'code' => 'unknown_profile',
            'name' => 'Profil inconnu',
            'is_system' => false,
        ]);
        $unknownProfileUser = $this->makeUser('unknown@example.test');
        $unknownProfileUser->role()->associate($unknownRole);
        $unknownProfileUser->save();

        $this->get('/employee/mon-dossier')
            ->assertRedirect(route('filament.employee.auth.login'));

        foreach ([$manager, $technicalAdmin, $noProfile, $unknownProfileUser] as $user) {
            $this->flushSession();

            $this->actingAs($user)
                ->get('/employee/mon-dossier')
                ->assertForbidden();
        }
    }

    public function test_profile_page_livewire_direct_uses_server_side_authorization_and_ownership(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, [
            'birth_name' => 'Alpha',
            'personal_email' => 'alice@example.test',
        ]);
        $employeeB = $this->createEmployeeAs($manager, [
            'birth_name' => 'Beta',
            'personal_email' => 'bob@example.test',
        ]);
        $userA = $this->linkEmployeeUser($employeeA, 'employee-a@example.test', $manager);
        $unlinked = $this->makeUser('unlinked@example.test', SystemRole::Employee);

        $this->actingAs($userA);

        Livewire::test(EmployeeProfile::class)
            ->assertOk()
            ->assertSee('Alpha')
            ->assertSee('alice@example.test')
            ->assertDontSee('Beta')
            ->assertDontSee('bob@example.test');

        $this->actingAs($unlinked);

        Livewire::test(EmployeeProfile::class)
            ->assertOk()
            ->assertSee('Aucun dossier salarié n’est associé à votre compte.')
            ->assertDontSee('Alpha');

        $employeeRole = Role::query()->where('code', SystemRole::Employee->value)->firstOrFail();
        $employeeRole->permissions()->detach(
            Permission::query()->where('code', 'employees.self.view')->firstOrFail(),
        );
        Auth::forgetGuards();
        $this->actingAs($userA);

        Livewire::test(EmployeeProfile::class)
            ->assertForbidden();

        $this->assertFalse($userA->fresh()?->can('view', $employeeB) ?? true);
    }

    private function linkEmployeeUser(Employee $employee, string $email, User $manager): User
    {
        $user = $this->makeUser($email, SystemRole::Employee);
        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);
        $employee->refresh();

        return $user->refresh();
    }
}
