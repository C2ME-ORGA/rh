<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\UpdateEmployeeBankDetails;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Filament\Resources\Employees\Pages\CreateEmployee as CreateEmployeePage;
use App\Domains\Employees\Filament\Resources\Employees\Pages\EditEmployee as EditEmployeePage;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ListEmployees;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ManageEmployeeBankDetails;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Policies\EmployeePolicy;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

class EmployeeFilamentResourceTest extends EmployeeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_employee_resource_is_discovered_in_admin_panel(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertContains(EmployeeResource::class, $panel->getResources());
    }

    public function test_list_page_shows_and_searches_employees_without_exposing_bank_details(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);

        $first = $this->createEmployeeAs($actor);
        $second = $this->createEmployeeAs($actor, [
            'birth_name' => 'Martin',
            'first_names' => 'Paul',
            'personal_email' => 'paul.martin@example.test',
        ]);
        app(UpdateEmployeeBankDetails::class)->execute($first, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $this->actingAs($actor);

        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$first, $second])
            ->searchTable('0002')
            ->assertCanSeeTableRecords([$second])
            ->assertCanNotSeeTableRecords([$first])
            ->assertDontSee('FR7630006000011234567890189')
            ->assertDontSee('AGRIFRPP');

        Livewire::test(ListEmployees::class)
            ->searchTable('Martin')
            ->assertCanSeeTableRecords([$second])
            ->assertCanNotSeeTableRecords([$first]);
    }

    public function test_create_page_creates_employee_through_action_with_automatic_number(): void
    {
        $actor = $this->makeUser();
        $this->grantPermissions($actor, [EmployeePolicy::ABILITY_CREATE, EmployeePolicy::ABILITY_VIEW]);
        $this->actingAs($actor);

        Livewire::test(CreateEmployeePage::class)
            ->assertFormFieldDisabled('employee_number')
            ->fillForm($this->employeeData())
            ->call('create')
            ->assertHasNoFormErrors();

        $employee = Employee::query()->first();

        $this->assertNotNull($employee);
        $this->assertSame('0001', $employee->employee_number);
        $this->assertSame('Dupont', $employee->birth_name);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(0, EmployeeBankDetails::query()->count());
    }

    public function test_view_and_edit_pages_do_not_expose_bank_details_and_edit_uses_action(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $this->actingAs($actor);

        Livewire::test(ViewEmployee::class, ['record' => $employee->getKey()])
            ->assertSee('0001')
            ->assertSee('Dupont')
            ->assertSee('jeanne.dupont@example.test')
            ->assertDontSee('FR7630006000011234567890189')
            ->assertDontSee('AGRIFRPP')
            ->assertActionVisible('bankDetails');

        Livewire::test(EditEmployeePage::class, ['record' => $employee->getKey()])
            ->fillForm(['city' => 'Marseille'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Marseille', $employee->fresh()?->city);
    }

    public function test_deactivate_action_from_view_page_preserves_record_and_hides_delete(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $this->actingAs($actor);

        Livewire::test(ViewEmployee::class, ['record' => $employee->getKey()])
            ->assertActionDoesNotExist('delete')
            ->callAction('deactivate')
            ->assertHasNoActionErrors();

        $fresh = $employee->fresh();

        $this->assertNotNull($fresh);
        $this->assertSame(EmployeeStatus::Inactive, $fresh->status);
    }

    public function test_bank_details_page_allows_dedicated_consultation_and_update(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $this->actingAs($actor);

        Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()])
            ->fillForm([
                'iban' => 'FR7630006000011234567890189',
                'bic' => 'AGRIFRPP',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1, EmployeeBankDetails::query()->count());
        $this->assertSame('FR7630006000011234567890189', $employee->fresh()?->bankDetails?->iban);
        $this->assertNotSame(
            'FR7630006000011234567890189',
            DB::table('employee_bank_details')->value('iban'),
        );

        Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()])
            ->assertFormFieldEnabled('iban')
            ->assertFormFieldEnabled('bic')
            ->assertSee('Enregistrer')
            ->fillForm([
                'iban' => 'DE89370400440532013000',
                'bic' => 'COBADEFFXXX',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1, EmployeeBankDetails::query()->count());
        $this->assertSame('DE89370400440532013000', $employee->fresh()?->bankDetails?->iban);
    }

    public function test_bank_details_page_is_read_only_without_update_permission(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        app(UpdateEmployeeBankDetails::class)->execute($employee, [
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ], $actor);

        $viewer = $this->makeUser('viewer@example.test');
        $this->grantPermissions($viewer, [
            EmployeePolicy::ABILITY_VIEW,
            EmployeePolicy::ABILITY_VIEW_BANK_DETAILS,
        ]);

        $this->actingAs($viewer);

        Livewire::test(ManageEmployeeBankDetails::class, ['record' => $employee->getKey()])
            ->assertFormFieldDisabled('iban')
            ->assertFormFieldDisabled('bic')
            ->assertDontSee('Enregistrer');
    }
}
