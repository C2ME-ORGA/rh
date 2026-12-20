<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Actions\DeactivateEmployee;
use App\Domains\Employees\Actions\UpdateEmployee;
use App\Domains\Employees\Actions\UpdateEmployeeBankDetails;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Events\EmployeeBankDetailsUpdated;
use App\Domains\Employees\Events\EmployeeCreated;
use App\Domains\Employees\Events\EmployeeDeactivated;
use App\Domains\Employees\Events\EmployeeUpdated;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Policies\EmployeePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

class EmployeeManagementTest extends EmployeeTestCase
{
    public function test_administrative_data_are_validated_server_side(): void
    {
        $actor = $this->makeUser();
        $this->grantPermissions($actor, [EmployeePolicy::ABILITY_CREATE]);

        try {
            app(CreateEmployee::class)->execute([
                ...$this->employeeData(),
                'personal_email' => 'adresse-invalide',
                'country_code' => 'FRA',
                'dependents_count' => -1,
            ], $actor);

            $this->fail('La validation aurait dû échouer.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            $this->assertArrayHasKey('personal_email', $errors);
            $this->assertArrayHasKey('country_code', $errors);
            $this->assertArrayHasKey('dependents_count', $errors);
        }

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_establishment_name_is_optional_and_limited_to_150_characters(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor, [
            'establishment_name' => str_repeat('A', 150),
        ]);

        $this->assertSame(str_repeat('A', 150), $employee->fresh()?->establishment_name);

        $updated = app(UpdateEmployee::class)->execute($employee, [
            'establishment_name' => '',
        ], $actor);

        $this->assertNull($updated->establishment_name);

        try {
            app(UpdateEmployee::class)->execute($employee, [
                'establishment_name' => str_repeat('A', 151),
            ], $actor);
            $this->fail('La longueur maximale de l’établissement aurait dû être contrôlée.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('establishment_name', $exception->errors());
        }

        $this->assertNull($employee->fresh()?->establishment_name);
    }

    public function test_required_administrative_fields_and_manual_employee_number_are_rejected(): void
    {
        $actor = $this->makeUser();
        $this->grantPermissions($actor, [EmployeePolicy::ABILITY_CREATE]);

        try {
            app(CreateEmployee::class)->execute([
                'employee_number' => '9999',
                'birth_name' => 'Dupont',
            ], $actor);

            $this->fail('La validation aurait dû échouer.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            $this->assertArrayHasKey('employee_number', $errors);
            $this->assertArrayHasKey('first_names', $errors);
            $this->assertArrayHasKey('personal_email', $errors);
        }

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_update_employee_updates_administrative_fields_without_changing_status_or_number(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        $employee = $this->createEmployeeAs($actor);

        $updated = app(UpdateEmployee::class)->execute($employee, [
            'city' => 'Paris',
            'usage_name' => 'Martin',
            'address_complement' => 'Bâtiment B',
        ], $actor);

        $this->assertSame('Paris', $updated->city);
        $this->assertSame('Martin', $updated->usage_name);
        $this->assertSame('Bâtiment B', $updated->address_complement);
        $this->assertSame('0001', $updated->employee_number);
        $this->assertSame(EmployeeStatus::Active, $updated->status);

        $this->expectException(ValidationException::class);

        app(UpdateEmployee::class)->execute($employee, ['employee_number' => '9999'], $actor);
    }

    public function test_bank_details_can_be_absent_then_added_and_are_encrypted_hidden_and_single(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        $employee = $this->createEmployeeAs($actor);

        $this->assertNull($employee->bankDetails);
        $this->assertSame(0, EmployeeBankDetails::query()->count());

        $bankDetails = app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'fr76 3000 6000 0112 3456 7890 189',
            'bic' => 'agrifrpp',
        ], $actor);

        $this->assertSame('FR7630006000011234567890189', $bankDetails->iban);
        $this->assertSame('AGRIFRPP', $bankDetails->bic);
        $this->assertSame(1, EmployeeBankDetails::query()->count());

        $rawRow = (array) DB::table('employee_bank_details')->where('employee_id', $employee->getKey())->first();

        $this->assertNotSame('FR7630006000011234567890189', $rawRow['iban']);
        $this->assertNotSame('AGRIFRPP', $rawRow['bic']);
        $this->assertStringNotContainsString('FR7630006000011234567890189', (string) $rawRow['iban']);
        $this->assertStringNotContainsString('AGRIFRPP', (string) $rawRow['bic']);

        $serialized = json_encode($bankDetails->fresh());

        $this->assertIsString($serialized);
        $this->assertStringNotContainsString('FR7630006000011234567890189', $serialized);
        $this->assertStringNotContainsString('AGRIFRPP', $serialized);

        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ], $actor);

        $this->assertSame(1, EmployeeBankDetails::query()->count());
        $this->assertSame('DE89370400440532013000', $employee->fresh()->bankDetails?->iban);
    }

    public function test_bank_details_validation_rejects_invalid_iban_and_bic(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        $employee = $this->createEmployeeAs($actor);

        try {
            app(UpdateEmployeeBankDetails::class)->execute($employee, [
                'iban' => '123',
                'bic' => 'BAD',
            ], $actor);

            $this->fail('La validation bancaire aurait dû échouer.');
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            $this->assertArrayHasKey('iban', $errors);
            $this->assertArrayHasKey('bic', $errors);
        }

        $this->assertSame(0, EmployeeBankDetails::query()->count());
    }

    public function test_actions_refuse_unauthenticated_users(): void
    {
        $balance = 0;

        try {
            app(CreateEmployee::class)->execute($this->employeeData());
        } catch (AuthorizationException) {
            $balance++;
        }

        $this->assertSame(1, $balance);
    }

    public function test_actions_refuse_users_without_required_permission(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $unauthorized = $this->makeUser('unauthorized@example.test');

        try {
            app(UpdateEmployee::class)->execute($employee, ['city' => 'Paris'], $unauthorized);
            $this->fail('La modification aurait dû être refusée.');
        } catch (AuthorizationException) {
            $this->assertSame('Lyon', $employee->fresh()?->city);
        }

        try {
            app(DeactivateEmployee::class)->execute($employee, $unauthorized);
            $this->fail('La désactivation aurait dû être refusée.');
        } catch (AuthorizationException) {
            $this->assertSame(EmployeeStatus::Active, $employee->fresh()?->status);
        }

        try {
            app(UpdateEmployeeBankDetails::class)->execute($employee, [
                'iban' => 'DE89370400440532013000',
                'bic' => 'COBADEFFXXX',
            ], $unauthorized);
            $this->fail('La modification bancaire aurait dû être refusée.');
        } catch (AuthorizationException) {
            $this->assertSame(0, EmployeeBankDetails::query()->count());
        }
    }

    public function test_general_employee_permissions_do_not_grant_access_to_bank_details(): void
    {
        $actor = $this->makeUser();
        $this->grantPermissions($actor, [
            EmployeePolicy::ABILITY_VIEW,
            EmployeePolicy::ABILITY_CREATE,
            EmployeePolicy::ABILITY_UPDATE,
            EmployeePolicy::ABILITY_DEACTIVATE,
        ]);

        $employee = app(CreateEmployee::class)->execute($this->employeeData(), $actor);

        $this->assertFalse($actor->can('viewBankDetails', $employee));
        $this->assertFalse($actor->can('updateBankDetails', $employee));

        $this->expectException(AuthorizationException::class);

        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ], $actor);
    }

    public function test_sensitive_operations_dispatch_audit_events_with_actor_timestamp_and_no_bank_values(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        Event::fake([
            EmployeeCreated::class,
            EmployeeUpdated::class,
            EmployeeDeactivated::class,
            EmployeeBankDetailsUpdated::class,
        ]);

        $employee = $this->createEmployeeAs($actor);
        app(UpdateEmployee::class)->execute($employee, ['city' => 'Paris'], $actor);
        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);
        app(DeactivateEmployee::class)->execute($employee, $actor);

        Event::assertDispatched(EmployeeCreated::class, function (EmployeeCreated $event) use ($actor, $employee): bool {
            return $event->employeeId === $employee->id
                && $event->actorId === $actor->id
                && $event->occurredAt instanceof CarbonImmutable;
        });

        Event::assertDispatched(EmployeeUpdated::class, function (EmployeeUpdated $event) use ($actor, $employee): bool {
            return $event->employeeId === $employee->id
                && $event->actorId === $actor->id
                && $event->changedFields === ['city']
                && $event->occurredAt instanceof CarbonImmutable;
        });

        Event::assertDispatched(EmployeeDeactivated::class, function (EmployeeDeactivated $event) use ($actor, $employee): bool {
            return $event->employeeId === $employee->id
                && $event->actorId === $actor->id
                && $event->occurredAt instanceof CarbonImmutable;
        });

        Event::assertDispatched(EmployeeBankDetailsUpdated::class, function (EmployeeBankDetailsUpdated $event) use ($actor, $employee): bool {
            $payload = json_encode($event);

            return $event->employeeId === $employee->id
                && $event->actorId === $actor->id
                && $event->occurredAt instanceof CarbonImmutable
                && is_string($payload)
                && ! str_contains($payload, 'FR7630006000011234567890189')
                && ! str_contains($payload, 'AGRIFRPP');
        });
    }

    public function test_update_employee_without_actual_change_does_not_dispatch_event(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        DB::table('employees')
            ->where('id', $employee->getKey())
            ->update(['updated_at' => '2020-01-01 00:00:00']);

        Event::fake([EmployeeUpdated::class]);

        $updated = app(UpdateEmployee::class)->execute($employee, ['city' => 'Lyon'], $actor);

        Event::assertNotDispatched(EmployeeUpdated::class);
        $this->assertSame('Lyon', $updated->city);
        $this->assertSame(
            '2020-01-01 00:00:00',
            DB::table('employees')->where('id', $employee->getKey())->value('updated_at'),
        );
    }

    public function test_update_employee_reloads_current_database_state_before_detecting_changes(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        Employee::query()
            ->whereKey($employee->getKey())
            ->update(['city' => 'Paris']);

        Event::fake([EmployeeUpdated::class]);

        $updated = app(UpdateEmployee::class)->execute($employee, ['city' => 'Paris'], $actor);

        Event::assertNotDispatched(EmployeeUpdated::class);
        $this->assertSame('Paris', $updated->city);
        $this->assertSame('Paris', $employee->fresh()?->city);
    }

    public function test_update_employee_rejects_employee_number_change(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        try {
            app(UpdateEmployee::class)->execute($employee, ['employee_number' => '9999'], $actor);
            $this->fail('La modification du matricule aurait dû être refusée.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('employee_number', $exception->errors());
        }

        $this->assertSame('0001', $employee->fresh()?->employee_number);
    }

    public function test_bank_details_employee_id_is_not_mass_assignable(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        $bankDetails = new EmployeeBankDetails([
            'employee_id' => $employee->getKey(),
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ]);

        $this->assertNull($bankDetails->employee_id);
        $this->assertSame('FR7630006000011234567890189', $bankDetails->iban);
        $this->assertSame('AGRIFRPP', $bankDetails->bic);
    }

    public function test_bank_details_are_unique_per_employee(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        $employee->bankDetails()->create([
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ]);

        $this->expectException(QueryException::class);

        $employee->bankDetails()->create([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);
    }

    public function test_bank_details_update_uses_a_single_row_across_employee_instances(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        $firstInstance = Employee::query()->findOrFail($employee->getKey());
        $secondInstance = Employee::query()->findOrFail($employee->getKey());

        app(UpdateEmployeeBankDetails::class)->execute($firstInstance, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        app(UpdateEmployeeBankDetails::class)->execute($secondInstance, [
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ], $actor);

        $this->assertSame(1, EmployeeBankDetails::query()->count());
        $this->assertSame('DE89370400440532013000', $employee->fresh()?->bankDetails?->iban);
    }

    public function test_employee_serialization_hides_personal_data(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor, [
            'birth_name' => 'SecretLastName',
            'first_names' => 'SecretFirstName',
            'birth_place' => 'SecretCity',
            'address' => '1 Secret Street',
            'personal_phone' => '0600000000',
            'personal_email' => 'secret@example.test',
        ]);

        $serialized = json_encode($employee->fresh());

        $this->assertIsString($serialized);
        $this->assertStringContainsString('0001', $serialized);
        $this->assertStringNotContainsString('SecretLastName', $serialized);
        $this->assertStringNotContainsString('SecretFirstName', $serialized);
        $this->assertStringNotContainsString('SecretCity', $serialized);
        $this->assertStringNotContainsString('1 Secret Street', $serialized);
        $this->assertStringNotContainsString('0600000000', $serialized);
        $this->assertStringNotContainsString('secret@example.test', $serialized);
    }

    public function test_bank_details_update_does_not_log_iban_or_bic_in_clear(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $messages = [];

        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$messages): void {
            $messages[] = $event->message.' '.json_encode($event->context);
        });

        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $logs = implode("\n", $messages);

        $this->assertStringNotContainsString('FR7630006000011234567890189', $logs);
        $this->assertStringNotContainsString('AGRIFRPP', $logs);
    }
}
