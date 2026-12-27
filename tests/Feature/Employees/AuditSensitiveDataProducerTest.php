<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\UpdateEmployeeBankDetails;
use App\Domains\Employees\Filament\Resources\Employees\Pages\EditEmployee;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ListEmployees;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ManageEmployeeBankDetails;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Authorization\Enums\SystemRole;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;

class AuditSensitiveDataProducerTest extends EmployeeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_bank_details_update_emits_event_with_bank_record_resource_and_no_values(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);

        $bankDetails = app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);
        $keys = array_keys($properties);
        sort($keys, SORT_STRING);

        $this->assertSame('sensitive_data.updated', $row->description);
        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $actor->getKey(), (int) $row->causer_id);
        $this->assertSame(EmployeeBankDetails::class, $row->subject_type);
        $this->assertSame((int) $bankDetails->getKey(), (int) $row->subject_id);
        $this->assertNull($row->attribute_changes);
        $this->assertNull($row->event);
        $this->assertSame(
            ['actor_type', 'failure_reason', 'ip_address', 'operation', 'outcome', 'source'],
            $keys,
        );
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertNull($properties['failure_reason']);
        $this->assertSame('web', $properties['source']);
        $this->assertSame('update', $properties['operation']);

        $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('FR7630006000011234567890189', $serializedRow);
        $this->assertStringNotContainsString('AGRIFRPP', $serializedRow);
    }

    public function test_bank_details_update_without_actual_change_emits_no_event(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $this->createBankDetails($employee, 'FR7630006000011234567890189', 'AGRIFRPP');

        $bankDetails = app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $this->assertTrue($bankDetails->exists);
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_second_bank_details_save_without_change_emits_no_additional_event(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);

        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ], $actor);

        $this->assertDatabaseCount('activity_log', 1);

        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ], $actor);

        $this->assertDatabaseCount('activity_log', 1);
        $this->assertSame(0, DB::connection()->transactionLevel());

        $rows = DB::table('activity_log')->get();
        $serializedRows = json_encode($rows->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('DE89370400440532013000', $serializedRows);
        $this->assertStringNotContainsString('COBADEFFXXX', $serializedRows);
    }

    public function test_bank_details_update_rolls_back_when_audit_write_fails(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $existing = $this->createBankDetails($employee, 'FR7630006000011234567890189', 'AGRIFRPP');
        $logger = new class implements AuditLogger
        {
            public ?AuditEventData $recordedEvent = null;

            public function record(AuditEventData $event): void
            {
                $this->recordedEvent = $event;

                throw new RuntimeException('Audit indisponible');
            }
        };
        $this->app->instance(AuditLogger::class, $logger);

        try {
            app(UpdateEmployeeBankDetails::class)->execute($employee, [
                'iban' => 'DE89370400440532013000',
                'bic' => 'COBADEFFXXX',
            ], $actor);
            $this->fail('L’échec d’écriture Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $fresh = $existing->fresh();

        $this->assertSame('FR7630006000011234567890189', $fresh?->iban);
        $this->assertSame('AGRIFRPP', $fresh?->bic);
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertDatabaseMissing('activity_log', ['description' => 'sensitive_data.updated']);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertNotNull($logger->recordedEvent);
        $this->assertSame('sensitive_data.updated', $logger->recordedEvent->action);
        $this->assertSame(EmployeeBankDetails::class, $logger->recordedEvent->subjectType);
        $this->assertSame((int) $existing->getKey(), $logger->recordedEvent->subjectId);

        $serializedEvent = json_encode([
            'action' => $logger->recordedEvent->action,
            'subjectType' => $logger->recordedEvent->subjectType,
            'subjectId' => $logger->recordedEvent->subjectId,
            'properties' => $logger->recordedEvent->properties,
        ], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('FR7630006000011234567890189', $serializedEvent);
        $this->assertStringNotContainsString('AGRIFRPP', $serializedEvent);
        $this->assertStringNotContainsString('DE89370400440532013000', $serializedEvent);
        $this->assertStringNotContainsString('COBADEFFXXX', $serializedEvent);
    }

    public function test_bank_details_page_effective_modification_logs_one_updated_event_without_leaking_values(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $bankDetails = $this->createBankDetails($employee, 'FR7630006000011234567890189', 'AGRIFRPP');
        $this->actingAs($actor);

        Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()])
            ->fillForm([
                'iban' => 'DE89370400440532013000',
                'bic' => 'COBADEFFXXX',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $bankDetails->fresh();

        $this->assertSame('DE89370400440532013000', $fresh?->iban);
        $this->assertSame('COBADEFFXXX', $fresh?->bic);
        $this->assertDatabaseCount('activity_log', 2);
        $this->assertSame(
            1,
            DB::table('activity_log')->where('description', 'sensitive_data.accessed')->count(),
        );
        $this->assertSame(
            1,
            DB::table('activity_log')->where('description', 'sensitive_data.updated')->count(),
        );

        $updatedRow = DB::table('activity_log')
            ->where('description', 'sensitive_data.updated')
            ->firstOrFail();
        $properties = $this->decodeProperties($updatedRow->properties);

        $this->assertSame((new User)->getMorphClass(), $updatedRow->causer_type);
        $this->assertSame((int) $actor->getKey(), (int) $updatedRow->causer_id);
        $this->assertSame(EmployeeBankDetails::class, $updatedRow->subject_type);
        $this->assertSame((int) $bankDetails->getKey(), (int) $updatedRow->subject_id);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertSame('web', $properties['source']);
        $this->assertSame('update', $properties['operation']);

        $serializedRows = json_encode(
            DB::table('activity_log')->orderBy('id')->get()->all(),
            JSON_THROW_ON_ERROR,
        );
        $this->assertStringNotContainsString('FR7630006000011234567890189', $serializedRows);
        $this->assertStringNotContainsString('AGRIFRPP', $serializedRows);
        $this->assertStringNotContainsString('DE89370400440532013000', $serializedRows);
        $this->assertStringNotContainsString('COBADEFFXXX', $serializedRows);
    }

    public function test_bank_details_page_logs_one_access_for_existing_data_and_not_the_post_save_reload(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $bankDetails = $this->createBankDetails($employee, 'FR7630006000011234567890189', 'AGRIFRPP');
        $this->actingAs($actor);

        Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()])
            ->assertFormFieldEnabled('iban')
            ->call('save');

        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame('sensitive_data.accessed', $row->description);
        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $actor->getKey(), (int) $row->causer_id);
        $this->assertSame(EmployeeBankDetails::class, $row->subject_type);
        $this->assertSame((int) $bankDetails->getKey(), (int) $row->subject_id);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertSame('web', $properties['source']);
        $this->assertSame('read', $properties['operation']);

        $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('FR7630006000011234567890189', $serializedRow);
        $this->assertStringNotContainsString('AGRIFRPP', $serializedRow);
    }

    public function test_bank_details_page_without_existing_record_logs_no_access(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $this->actingAs($actor);

        Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()]);

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_non_sensitive_pages_do_not_log_sensitive_data_access(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $this->createBankDetails($employee, 'FR7630006000011234567890189', 'AGRIFRPP');
        $this->actingAs($actor);

        Livewire::test(ListEmployees::class);
        Livewire::test(ViewEmployee::class, ['record' => $employee->getKey()]);
        Livewire::test(EditEmployee::class, ['record' => $employee->getKey()]);

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_bank_details_page_does_not_render_data_when_access_audit_fails(): void
    {
        $actor = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $this->createBankDetails($employee, 'FR7630006000011234567890189', 'AGRIFRPP');
        $this->actingAs($actor);
        $this->app->instance(AuditLogger::class, $this->throwingLogger());

        try {
            Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()]);
            $this->fail('L’échec d’écriture Audit aurait dû être propagé.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Audit indisponible', $exception->getMessage());
        }

        $this->assertDatabaseCount('activity_log', 0);
    }

    private function createBankDetails(Employee $employee, string $iban, string $bic): EmployeeBankDetails
    {
        $bankDetails = new EmployeeBankDetails([
            'iban' => $iban,
            'bic' => $bic,
        ]);
        $bankDetails->employee_id = $employee->getKey();
        $bankDetails->save();

        return $bankDetails;
    }

    private function throwingLogger(): AuditLogger
    {
        return new class implements AuditLogger
        {
            public function record(AuditEventData $event): void
            {
                throw new RuntimeException('Audit indisponible');
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeProperties(string $properties): array
    {
        $decoded = json_decode($properties, true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }
}
