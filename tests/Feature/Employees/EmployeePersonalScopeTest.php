<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Actions\DeactivateEmployee;
use App\Domains\Employees\Actions\UpdateEmployee;
use App\Domains\Employees\Actions\UpdateEmployeeBankDetails;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class EmployeePersonalScopeTest extends EmployeeTestCase
{
    public function test_employee_can_only_view_own_employee_and_never_global_or_bank_access(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, ['birth_name' => 'Alpha']);
        $employeeB = $this->createEmployeeAs($manager, ['birth_name' => 'Beta']);
        $userA = $this->linkEmployeeUser($employeeA, 'employee-a@example.test', $manager);
        $userB = $this->linkEmployeeUser($employeeB, 'employee-b@example.test', $manager);

        $bankDetailsA = $employeeA->bankDetails()->create([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);
        $bankDetailsB = $employeeB->bankDetails()->create([
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ]);

        $this->assertTrue($userA->can('employees.self.view'));
        $this->assertTrue($userA->can('viewOwnProfile', Employee::class));
        $this->assertTrue($userA->can('view', $employeeA));
        $this->assertFalse($userA->can('view', $employeeB));
        $this->assertFalse($userA->can('viewAny', Employee::class));
        $this->assertFalse($userA->can('create', Employee::class));
        $this->assertFalse($userA->can('update', $employeeA));
        $this->assertFalse($userA->can('update', $employeeB));
        $this->assertFalse($userA->can('deactivate', $employeeA));
        $this->assertFalse($userA->can('deactivate', $employeeB));
        $this->assertFalse($userA->can('viewBankDetails', $employeeA));
        $this->assertFalse($userA->can('viewBankDetails', $employeeB));
        $this->assertFalse($userA->can('updateBankDetails', $employeeA));
        $this->assertFalse($userA->can('updateBankDetails', $employeeB));
        $this->assertFalse(Gate::forUser($userA)->allows('view', $bankDetailsA));
        $this->assertFalse(Gate::forUser($userA)->allows('update', $bankDetailsA));
        $this->assertFalse(Gate::forUser($userA)->allows('view', $bankDetailsB));
        $this->assertFalse(Gate::forUser($userA)->allows('update', $bankDetailsB));
        $this->assertFalse($userA->can('delete', $employeeA));

        $this->assertTrue($userB->can('view', $employeeB));
        $this->assertFalse($userB->can('view', $employeeA));
    }

    public function test_employee_profile_permission_does_not_grant_any_global_employee_permission(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $user = $this->linkEmployeeUser($employee, 'employee@example.test', $manager);

        $this->assertTrue(Gate::forUser($user)->allows('employees.self.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.create'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.update'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.deactivate'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.bank-details.view'));
        $this->assertFalse(Gate::forUser($user)->allows('employees.bank-details.update'));
    }

    public function test_employee_cannot_execute_direct_server_actions_on_own_or_other_record(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, ['birth_name' => 'Alpha']);
        $employeeB = $this->createEmployeeAs($manager, ['birth_name' => 'Beta']);
        $userA = $this->linkEmployeeUser($employeeA, 'employee-a@example.test', $manager);

        $refusedActions = [
            fn () => app(CreateEmployee::class)->execute($this->employeeData(), $userA),
            fn () => app(UpdateEmployee::class)->execute($employeeA, ['city' => 'Paris'], $userA),
            fn () => app(UpdateEmployee::class)->execute($employeeB, ['city' => 'Paris'], $userA),
            fn () => app(DeactivateEmployee::class)->execute($employeeA, $userA),
            fn () => app(DeactivateEmployee::class)->execute($employeeB, $userA),
            fn () => app(UpdateEmployeeBankDetails::class)->execute($employeeA, [
                'iban' => 'DE89370400440532013000',
                'bic' => 'COBADEFFXXX',
            ], $userA),
            fn () => app(UpdateEmployeeBankDetails::class)->execute($employeeB, [
                'iban' => 'DE89370400440532013000',
                'bic' => 'COBADEFFXXX',
            ], $userA),
        ];

        foreach ($refusedActions as $action) {
            try {
                $action();
                $this->fail('Une action serveur aurait dû être refusée au profil Salarié.');
            } catch (AuthorizationException) {
                // Comportement attendu.
            }
        }

        $this->assertSame(2, Employee::query()->count());
        $this->assertSame('Lyon', $employeeA->fresh()?->city);
        $this->assertSame('Lyon', $employeeB->fresh()?->city);
        $this->assertSame(EmployeeStatus::Active, $employeeA->fresh()?->status);
        $this->assertSame(EmployeeStatus::Active, $employeeB->fresh()?->status);
        $this->assertSame(0, $employeeA->bankDetails()->count());
        $this->assertSame(0, $employeeB->bankDetails()->count());
    }

    public function test_employee_without_associated_record_has_no_access_to_any_employee(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, ['birth_name' => 'Alpha']);
        $employeeB = $this->createEmployeeAs($manager, ['birth_name' => 'Beta']);
        $unlinkedEmployeeUser = $this->makeUser('unlinked@example.test', SystemRole::Employee);

        $this->assertTrue($unlinkedEmployeeUser->can('viewOwnProfile', Employee::class));
        $this->assertFalse($unlinkedEmployeeUser->can('view', $employeeA));
        $this->assertFalse($unlinkedEmployeeUser->can('view', $employeeB));
        $this->assertSame(0, Employee::query()->visibleTo($unlinkedEmployeeUser)->count());
    }

    public function test_employee_without_self_permission_is_denied_even_when_linked(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $roleWithoutPermissions = Role::query()->create([
            'code' => 'employee_without_permission',
            'name' => 'Salarié sans capacité personnelle',
            'is_system' => false,
        ]);
        $user = $this->makeUser('no-permission@example.test');
        $user->role()->associate($roleWithoutPermissions);
        $user->save();
        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);

        $this->assertFalse($user->can('viewOwnProfile', Employee::class));
        $this->assertFalse($user->can('view', $employee));
        $this->assertSame(0, Employee::query()->visibleTo($user)->count());

        try {
            app(UpdateEmployee::class)->execute($employee, ['city' => 'Paris'], $user);
            $this->fail('Un utilisateur sans permission personnelle aurait dû être refusé.');
        } catch (AuthorizationException) {
            $this->assertSame('Lyon', $employee->fresh()?->city);
        }
    }

    public function test_management_keeps_global_access_even_when_its_account_is_linked_to_an_employee(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, ['birth_name' => 'Alpha']);
        $employeeB = $this->createEmployeeAs($manager, ['birth_name' => 'Beta']);
        app(EmployeeAccountManager::class)->attach($employeeA, $manager, $manager);
        $manager->refresh();

        $bankDetailsB = $employeeB->bankDetails()->create([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);

        $this->assertTrue($manager->can('viewAny', Employee::class));
        $this->assertTrue($manager->can('view', $employeeA));
        $this->assertTrue($manager->can('view', $employeeB));
        $this->assertTrue($manager->can('update', $employeeA));
        $this->assertTrue($manager->can('update', $employeeB));
        $this->assertTrue($manager->can('deactivate', $employeeB));
        $this->assertTrue($manager->can('viewBankDetails', $employeeB));
        $this->assertTrue($manager->can('updateBankDetails', $employeeB));
        $this->assertTrue(Gate::forUser($manager)->allows('view', $bankDetailsB));
        $this->assertSame(
            [$employeeA->getKey(), $employeeB->getKey()],
            Employee::query()->visibleTo($manager)->orderBy('id')->pluck('id')->all(),
        );
    }

    public function test_technical_admin_has_no_employee_access_without_business_permission(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);

        $this->assertFalse($technicalAdmin->can('viewAny', Employee::class));
        $this->assertFalse($technicalAdmin->can('view', $employee));
        $this->assertFalse($technicalAdmin->can('create', Employee::class));
        $this->assertFalse($technicalAdmin->can('update', $employee));
        $this->assertFalse($technicalAdmin->can('deactivate', $employee));
        $this->assertFalse($technicalAdmin->can('viewBankDetails', $employee));
        $this->assertSame(0, Employee::query()->visibleTo($technicalAdmin)->count());
    }

    public function test_visible_to_scope_and_resource_query_restrict_employee_without_global_eloquent_scope(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, ['birth_name' => 'Alpha']);
        $employeeB = $this->createEmployeeAs($manager, ['birth_name' => 'Beta']);
        $userA = $this->linkEmployeeUser($employeeA, 'employee-a@example.test', $manager);
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $noProfile = $this->makeUser('no-profile@example.test');

        $this->assertSame(
            [$employeeA->getKey()],
            Employee::query()->visibleTo($userA)->pluck('id')->all(),
        );
        $this->assertSame(
            [$employeeA->getKey(), $employeeB->getKey()],
            Employee::query()->visibleTo($manager)->orderBy('id')->pluck('id')->all(),
        );
        $this->assertSame([], Employee::query()->visibleTo($technicalAdmin)->pluck('id')->all());
        $this->assertSame([], Employee::query()->visibleTo($noProfile)->pluck('id')->all());
        $this->assertSame(2, Employee::query()->count());

        Auth::login($userA);
        $this->assertSame([$employeeA->getKey()], EmployeeResource::getEloquentQuery()->pluck('id')->all());

        Auth::login($manager);
        $this->assertSame(
            [$employeeA->getKey(), $employeeB->getKey()],
            EmployeeResource::getEloquentQuery()->orderBy('id')->pluck('id')->all(),
        );

        Auth::login($technicalAdmin);
        $this->assertSame([], EmployeeResource::getEloquentQuery()->pluck('id')->all());
    }

    private function linkEmployeeUser(Employee $employee, string $email, User $manager): User
    {
        $user = $this->makeUser($email, SystemRole::Employee);
        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);
        $employee->refresh();

        return $user->refresh();
    }
}
