<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Actions\DeactivateEmployee;
use App\Domains\Employees\Actions\UpdateEmployeeBankDetails;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Events\EmployeeDeactivated;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Policies\EmployeePolicy;
use App\Domains\Employees\Services\EmployeeNumberGenerator;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class EmployeeNumberAndLifecycleTest extends EmployeeTestCase
{
    public function test_employee_can_be_created_without_a_user_account_and_with_automatic_number(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $usersBefore = User::query()->count();

        $employee = $this->createEmployeeAs($actor);

        $this->assertSame('0001', $employee->employee_number);
        $this->assertSame(EmployeeStatus::Active, $employee->status);
        $this->assertSame('2026-01-05', $employee->company_entry_date->toDateString());
        $this->assertSame(1, Employee::query()->count());
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertNull($employee->bankDetails);
    }

    public function test_employee_numbers_are_generated_sequentially_with_minimum_four_digits_and_no_9999_cap(): void
    {
        $actor = $this->makeUser();
        $this->grantPermissions($actor, [EmployeePolicy::ABILITY_CREATE]);

        $first = app(CreateEmployee::class)->execute($this->employeeData(), $actor);
        $second = app(CreateEmployee::class)->execute($this->employeeData(), $actor);
        $third = app(CreateEmployee::class)->execute($this->employeeData(), $actor);

        $this->assertSame(['0001', '0002', '0003'], [
            $first->employee_number,
            $second->employee_number,
            $third->employee_number,
        ]);

        DB::table('employee_number_sequences')
            ->where('id', 1)
            ->update(['last_number' => 9999]);

        $tenThousandth = app(CreateEmployee::class)->execute($this->employeeData(), $actor);

        $this->assertSame('10000', $tenThousandth->employee_number);
    }

    public function test_employee_number_is_unique_in_database(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $this->createEmployeeAs($actor);

        $row = (array) DB::table('employees')->first();
        unset($row['id']);

        $this->expectException(QueryException::class);

        DB::table('employees')->insert($row);
    }

    public function test_employee_number_is_immutable_after_attribution(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        try {
            $employee->employee_number = '9999';
            $employee->save();
            $this->fail('Le matricule aurait dû être immuable.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immuable', $exception->getMessage());
        }

        $this->assertSame('0001', $employee->fresh()?->employee_number);
    }

    public function test_employee_number_is_immutable_through_save_quietly(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        try {
            $employee->employee_number = '9999';
            $employee->saveQuietly();
            $this->fail('Le matricule aurait dû être immuable via saveQuietly().');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immuable', $exception->getMessage());
        }

        $this->assertSame('0001', $employee->fresh()?->employee_number);
    }

    public function test_employee_number_is_immutable_through_mass_update(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        try {
            Employee::query()
                ->whereKey($employee->getKey())
                ->update(['employee_number' => '9999']);
            $this->fail('Le matricule aurait dû être immuable via une mise à jour de masse.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immuable', $exception->getMessage());
        }

        try {
            Employee::query()
                ->whereKey($employee->getKey())
                ->increment('employee_number');
            $this->fail('Le matricule aurait dû être immuable via un incrément de masse.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immuable', $exception->getMessage());
        }

        $this->assertSame('0001', $employee->fresh()?->employee_number);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function employeeNumberMassMutationProvider(): array
    {
        $cases = [];

        foreach (['increment', 'decrement', 'incrementEach', 'decrementEach'] as $operation) {
            foreach (['employee_number', 'employees.employee_number'] as $column) {
                $cases["{$operation} with {$column}"] = [$operation, $column];
            }
        }

        return $cases;
    }

    #[DataProvider('employeeNumberMassMutationProvider')]
    public function test_employee_number_is_immutable_through_mass_increment_and_decrement_extra(
        string $operation,
        string $employeeNumberColumn,
    ): void {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $query = Employee::query()->whereKey($employee->getKey());

        try {
            match ($operation) {
                'increment' => $query->increment('dependents_count', 1, [$employeeNumberColumn => '9999']),
                'decrement' => $query->decrement('dependents_count', 1, [$employeeNumberColumn => '9999']),
                'incrementEach' => $query->incrementEach(['dependents_count' => 1], [$employeeNumberColumn => '9999']),
                'decrementEach' => $query->decrementEach(['dependents_count' => 1], [$employeeNumberColumn => '9999']),
                default => throw new RuntimeException('Opération de test inconnue.'),
            };

            $this->fail("Le matricule aurait dû être immuable via {$operation}.");
        } catch (LogicException $exception) {
            $this->assertStringContainsString('immuable', $exception->getMessage());
        }

        $fresh = $employee->fresh();

        $this->assertSame('0001', $fresh?->employee_number);
        $this->assertSame(0, $fresh?->dependents_count);
    }

    public function test_ordinary_columns_can_still_be_incremented_and_decremented(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        Employee::query()
            ->whereKey($employee->getKey())
            ->increment('dependents_count', 2, ['establishment_name' => 'Siège']);

        $fresh = $employee->fresh();

        $this->assertSame(2, $fresh?->dependents_count);
        $this->assertSame('Siège', $fresh?->establishment_name);

        Employee::query()
            ->whereKey($employee->getKey())
            ->decrement('dependents_count', 1, ['establishment_name' => 'Annexe']);

        $fresh = $employee->fresh();

        $this->assertSame(1, $fresh?->dependents_count);
        $this->assertSame('Annexe', $fresh?->establishment_name);

        Employee::query()
            ->whereKey($employee->getKey())
            ->incrementEach(['dependents_count' => 3], ['establishment_name' => 'Agence']);

        $fresh = $employee->fresh();

        $this->assertSame(4, $fresh?->dependents_count);
        $this->assertSame('Agence', $fresh?->establishment_name);

        Employee::query()
            ->whereKey($employee->getKey())
            ->decrementEach(['dependents_count' => 2], ['establishment_name' => 'Siège']);

        $fresh = $employee->fresh();

        $this->assertSame(2, $fresh?->dependents_count);
        $this->assertSame('Siège', $fresh?->establishment_name);
        $this->assertSame('0001', $fresh?->employee_number);
    }

    public function test_employee_number_generator_refuses_call_outside_transaction(): void
    {
        DB::rollBack();

        try {
            $this->assertSame(0, DB::connection()->transactionLevel());

            app(EmployeeNumberGenerator::class)->next();
            $this->fail('La génération hors transaction aurait dû être refusée.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('transaction', $exception->getMessage());
        } finally {
            DB::beginTransaction();
        }

        $this->assertSame(0, (int) DB::table('employee_number_sequences')->where('id', 1)->value('last_number'));
    }

    public function test_employee_number_generator_works_inside_transaction(): void
    {
        $number = DB::transaction(
            fn (): string => app(EmployeeNumberGenerator::class)->next(),
        );

        $this->assertSame('0001', $number);
        $this->assertSame(1, (int) DB::table('employee_number_sequences')->where('id', 1)->value('last_number'));
    }

    public function test_employee_creation_failure_rolls_back_sequence_increment(): void
    {
        $actor = $this->makeUser();
        $this->grantPermissions($actor, [EmployeePolicy::ABILITY_CREATE]);

        $eventName = 'eloquent.creating: '.Employee::class;
        Event::listen($eventName, fn () => throw new RuntimeException('Échec simulé de création.'));

        try {
            app(CreateEmployee::class)->execute($this->employeeData(), $actor);
            $this->fail('La création aurait dû échouer.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Échec simulé de création.', $exception->getMessage());
        } finally {
            Event::forget($eventName);
        }

        $this->assertSame(0, Employee::query()->count());
        $this->assertSame(0, (int) DB::table('employee_number_sequences')->where('id', 1)->value('last_number'));

        $employee = app(CreateEmployee::class)->execute($this->employeeData(), $actor);

        $this->assertSame('0001', $employee->employee_number);
    }

    public function test_sequence_query_uses_lock_for_update_on_mysql_grammar(): void
    {
        $sql = strtolower(
            DB::connection('mysql')
                ->table('employee_number_sequences')
                ->where('id', 1)
                ->lockForUpdate()
                ->toSql(),
        );

        $this->assertStringContainsString('for update', $sql);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_deactivation_preserves_employee_record_bank_details_and_does_not_delete(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        $employee = $this->createEmployeeAs($actor);
        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR76 3000 6000 0112 3456 7890 189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        app(DeactivateEmployee::class)->execute($employee, $actor);

        $fresh = $employee->fresh();

        $this->assertNotNull($fresh);
        $this->assertSame(EmployeeStatus::Inactive, $fresh->status);
        $this->assertNotNull($fresh->bankDetails);
        $this->assertSame('FR7630006000011234567890189', $fresh->bankDetails?->iban);
        $this->assertSame('AGRIFRPP', $fresh->bankDetails?->bic);
        $this->assertSame(1, Employee::query()->count());
        $this->assertSame('0001', $fresh->employee_number);
    }

    public function test_deactivation_is_idempotent_and_does_not_reuse_number(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        $first = $this->createEmployeeAs($actor);
        app(DeactivateEmployee::class)->execute($first, $actor);
        app(DeactivateEmployee::class)->execute($first, $actor);

        $second = $this->createEmployeeAs($actor);

        $this->assertSame('0001', $first->fresh()?->employee_number);
        $this->assertSame('0002', $second->employee_number);
        $this->assertSame(EmployeeStatus::Inactive, $first->fresh()?->status);
    }

    public function test_deactivation_reloads_locked_employee_and_dispatches_event_once(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        Event::fake([EmployeeDeactivated::class]);

        app(DeactivateEmployee::class)->execute($employee, $actor);
        app(DeactivateEmployee::class)->execute($employee, $actor);

        Event::assertDispatchedTimes(EmployeeDeactivated::class, 1);
        $this->assertSame(EmployeeStatus::Inactive, $employee->fresh()?->status);
    }

    public function test_employee_cannot_be_deleted_physically_and_bank_details_are_preserved(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $attempts = [
            fn () => $employee->delete(),
            fn () => $employee->deleteQuietly(),
            fn () => Employee::query()->whereKey($employee->getKey())->delete(),
        ];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('Un salarié ne devrait pas pouvoir être supprimé physiquement.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('supprimé physiquement', $exception->getMessage());
            }
        }

        $fresh = $employee->fresh();

        $this->assertNotNull($fresh);
        $this->assertNotNull($fresh->bankDetails);
        $this->assertSame('FR7630006000011234567890189', $fresh->bankDetails?->iban);
        $this->assertSame('AGRIFRPP', $fresh->bankDetails?->bic);
        $this->assertSame(1, Employee::query()->count());
        $this->assertSame(1, EmployeeBankDetails::query()->count());
    }
}
