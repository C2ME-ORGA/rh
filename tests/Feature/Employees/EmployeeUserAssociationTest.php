<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Actions\UpdateEmployee;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class EmployeeUserAssociationTest extends EmployeeTestCase
{
    public function test_association_is_optional_and_available_from_user_and_employee_models(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $user = $this->makeUser('employee@example.test', SystemRole::Employee);

        $this->assertNull($employee->user_id);
        $this->assertNull($employee->user);
        $this->assertNull($user->employee);

        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);

        $employee->refresh();
        $user->refresh();

        $this->assertTrue($employee->user?->is($user) ?? false);
        $this->assertTrue($user->employee?->is($employee) ?? false);
    }

    public function test_attach_and_detach_are_controlled_and_do_not_modify_user_role(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');
        $accountManager = app(EmployeeAccountManager::class);

        $this->assertNull($target->role_id);

        $accountManager->attach($employee, $target, $manager);

        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
        $this->assertNull($target->fresh()?->role_id);

        $accountManager->detach($employee, $manager);

        $this->assertNull($employee->fresh()?->user_id);

        $accountManager->detach($employee, $manager);

        $this->assertNull($employee->fresh()?->user_id);
        $this->assertNull($target->fresh()?->role_id);
        $this->assertNull($target->fresh()?->employee);
    }

    public function test_account_manager_requires_global_employees_update_permission(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test', SystemRole::Employee);
        $accountManager = app(EmployeeAccountManager::class);

        $unauthorizedActors = [
            $this->makeUser('employee-actor@example.test', SystemRole::Employee),
            $this->makeUser('technical-actor@example.test', SystemRole::TechnicalAdmin),
            $this->makeUser('no-role-actor@example.test'),
        ];

        foreach ($unauthorizedActors as $actor) {
            try {
                $accountManager->attach($employee, $target, $actor);
                $this->fail('Une association aurait dû être refusée.');
            } catch (AuthorizationException) {
                $this->assertNull($employee->fresh()?->user_id);
            }
        }
    }

    public function test_account_manager_rejects_unauthenticated_actor(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');

        $this->expectException(AuthorizationException::class);

        app(EmployeeAccountManager::class)->attach($employee, $target);
    }

    public function test_account_manager_rejects_employee_already_associated(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $firstUser = $this->makeUser('first@example.test');
        $secondUser = $this->makeUser('second@example.test');
        $accountManager = app(EmployeeAccountManager::class);

        $accountManager->attach($employee, $firstUser, $manager);

        try {
            $accountManager->attach($employee, $secondUser, $manager);
            $this->fail('Un salarié déjà associé aurait dû être refusé.');
        } catch (LogicException) {
            $this->assertSame($firstUser->getKey(), $employee->fresh()?->user_id);
        }
    }

    public function test_account_manager_rejects_user_already_associated_to_another_employee(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $firstEmployee = $this->createEmployeeAs($manager);
        $secondEmployee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');
        $accountManager = app(EmployeeAccountManager::class);

        $accountManager->attach($firstEmployee, $target, $manager);

        try {
            $accountManager->attach($secondEmployee, $target, $manager);
            $this->fail('Un utilisateur déjà associé aurait dû être refusé.');
        } catch (LogicException) {
            $this->assertNull($secondEmployee->fresh()?->user_id);
            $this->assertSame($firstEmployee->getKey(), $target->fresh()?->employee?->getKey());
        }
    }

    public function test_account_manager_rejects_nonexistent_user(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $ghost = User::factory()->make();

        try {
            app(EmployeeAccountManager::class)->attach($employee, $ghost, $manager);
            $this->fail('Un utilisateur inexistant aurait dû être refusé.');
        } catch (ModelNotFoundException) {
            $this->assertNull($employee->fresh()?->user_id);
        }
    }

    public function test_database_enforces_unique_association_and_user_foreign_key(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $firstEmployee = $this->createEmployeeAs($manager);
        $secondEmployee = $this->createEmployeeAs($manager);
        $user = $this->makeUser('target@example.test');

        app(EmployeeAccountManager::class)->attach($firstEmployee, $user, $manager);

        try {
            DB::table('employees')
                ->where('id', $secondEmployee->getKey())
                ->update(['user_id' => $user->getKey()]);
            $this->fail('La contrainte unique aurait dû refuser une seconde association.');
        } catch (QueryException) {
            $this->assertNull($secondEmployee->fresh()?->user_id);
        }

        try {
            DB::table('employees')
                ->where('id', $secondEmployee->getKey())
                ->update(['user_id' => 999_999]);
            $this->fail('La clé étrangère aurait dû refuser un utilisateur inexistant.');
        } catch (QueryException) {
            $this->assertNull($secondEmployee->fresh()?->user_id);
        }
    }

    public function test_deleting_user_preserves_employee_and_clears_association(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $user = $this->makeUser('employee@example.test', SystemRole::Employee);

        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);
        $user->delete();

        $this->assertDatabaseMissing('users', ['id' => $user->getKey()]);
        $this->assertDatabaseHas('employees', [
            'id' => $employee->getKey(),
            'user_id' => null,
        ]);
        $this->assertNull($employee->fresh()?->user);
    }

    public function test_user_id_cannot_be_mass_assigned_or_changed_through_mass_updates(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');

        $employee->fill(['user_id' => $target->getKey()]);
        $this->assertNull($employee->user_id);

        try {
            Employee::query()
                ->whereKey($employee->getKey())
                ->update(['user_id' => $target->getKey()]);
            $this->fail('Une mise à jour de masse de user_id aurait dû être refusée.');
        } catch (LogicException) {
            $this->assertNull($employee->fresh()?->user_id);
        }

        try {
            Employee::query()
                ->whereKey($employee->getKey())
                ->increment('dependents_count', 1, ['user_id' => $target->getKey()]);
            $this->fail('Un incrément de masse modifiant user_id aurait dû être refusé.');
        } catch (LogicException) {
            $this->assertNull($employee->fresh()?->user_id);
        }
    }

    public function test_create_and_update_actions_reject_user_id_payloads(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $target = $this->makeUser('target@example.test');

        try {
            app(CreateEmployee::class)->execute([
                ...$this->employeeData(),
                'user_id' => $target->getKey(),
            ], $manager);
            $this->fail('La création avec user_id aurait dû être refusée.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user_id', $exception->errors());
        }

        $this->assertSame(0, Employee::query()->count());

        $employee = $this->createEmployeeAs($manager);

        try {
            app(UpdateEmployee::class)->execute($employee, [
                'city' => 'Paris',
                'user_id' => $target->getKey(),
            ], $manager);
            $this->fail('La modification avec user_id aurait dû être refusée.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user_id', $exception->errors());
        }

        $this->assertSame('Lyon', $employee->fresh()?->city);
        $this->assertNull($employee->fresh()?->user_id);
    }

    public function test_account_manager_writes_inside_a_database_transaction(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');
        $transactionLevel = null;

        DB::listen(function ($query) use (&$transactionLevel): void {
            if (str_starts_with(strtolower($query->sql), 'update "employees"')) {
                $transactionLevel = DB::transactionLevel();
            }
        });

        app(EmployeeAccountManager::class)->attach($employee, $target, $manager);

        $this->assertNotNull($transactionLevel);
        $this->assertGreaterThan(1, $transactionLevel);
        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
    }
}
