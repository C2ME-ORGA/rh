<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Filament\Resources\Employees\Pages\EditEmployee;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Policies\EmployeePolicy;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

class EmployeeAuthorizationTest extends EmployeeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(Authenticate::class);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_employee_policy_denies_by_default_and_grants_only_defined_abilities(): void
    {
        $actor = $this->makeUser();
        $employee = $this->createEmployeeAs($actor);
        $user = $this->makeUser('user@example.test');

        $this->assertFalse($user->can('viewAny', Employee::class));
        $this->assertFalse($user->can('view', $employee));
        $this->assertFalse($user->can('create', Employee::class));
        $this->assertFalse($user->can('update', $employee));
        $this->assertFalse($user->can('deactivate', $employee));
        $this->assertFalse($user->can('viewBankDetails', $employee));
        $this->assertFalse($user->can('updateBankDetails', $employee));

        $this->grantPermissions($user, [
            EmployeePolicy::ABILITY_VIEW,
            EmployeePolicy::ABILITY_CREATE,
            EmployeePolicy::ABILITY_UPDATE,
            EmployeePolicy::ABILITY_DEACTIVATE,
        ]);

        $this->assertTrue($user->can('viewAny', Employee::class));
        $this->assertTrue($user->can('view', $employee));
        $this->assertTrue($user->can('create', Employee::class));
        $this->assertTrue($user->can('update', $employee));
        $this->assertTrue($user->can('deactivate', $employee));
        $this->assertFalse($user->can('viewBankDetails', $employee));
        $this->assertFalse($user->can('updateBankDetails', $employee));
        $this->assertFalse($user->can('delete', $employee));
    }

    public function test_bank_details_policy_requires_dedicated_bank_permission(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);

        $bankDetails = $employee->bankDetails()->create([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);

        $user = $this->makeUser('user@example.test');
        $this->grantPermissions($user, [EmployeePolicy::ABILITY_VIEW, EmployeePolicy::ABILITY_UPDATE]);

        $this->assertFalse(Gate::forUser($user)->allows('view', $bankDetails));
        $this->assertFalse(Gate::forUser($user)->allows('update', $bankDetails));

        $this->grantPermissions($user, [EmployeePolicy::ABILITY_VIEW_BANK_DETAILS]);

        $this->assertTrue(Gate::forUser($user)->allows('view', $bankDetails));
        $this->assertFalse(Gate::forUser($user)->allows('update', $bankDetails));
        $this->assertFalse(Gate::forUser($user)->allows('delete', $bankDetails));
    }

    public function test_filament_routes_refuse_unauthorized_users_server_side(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $unauthorized = $this->makeUser('unauthorized@example.test');

        $this->actingAs($unauthorized)
            ->get(EmployeeResource::getUrl('index'))
            ->assertForbidden();

        $this->actingAs($unauthorized)
            ->get(EmployeeResource::getUrl('create'))
            ->assertForbidden();

        $this->actingAs($unauthorized)
            ->get(EmployeeResource::getUrl('view', ['record' => $employee]))
            ->assertForbidden();

        $this->actingAs($unauthorized)
            ->get(EmployeeResource::getUrl('edit', ['record' => $employee]))
            ->assertForbidden();

        $this->actingAs($unauthorized)
            ->get(EmployeeResource::getUrl('bank-details', ['record' => $employee]))
            ->assertForbidden();
    }

    public function test_edit_page_requires_view_permission_even_with_update_permission(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $user = $this->makeUser('editor@example.test');
        $this->grantPermissions($user, [EmployeePolicy::ABILITY_UPDATE]);

        $this->assertTrue($user->can('update', $employee));
        $this->assertFalse($user->can('view', $employee));

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('edit', ['record' => $employee]))
            ->assertForbidden();
    }

    public function test_edit_page_does_not_fill_form_before_view_permission_is_checked(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $user = $this->makeUser('editor@example.test');
        $this->grantPermissions($user, [EmployeePolicy::ABILITY_UPDATE]);

        EditEmployeeAuthorizationProbe::$fillFormCalled = false;
        $this->actingAs($user);

        Livewire::test(EditEmployeeAuthorizationProbe::class, [
            'record' => $employee->getKey(),
        ])->assertForbidden();

        $this->assertFalse(EditEmployeeAuthorizationProbe::$fillFormCalled);
    }

    public function test_edit_page_allows_user_with_view_and_update_permissions(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $user = $this->makeUser('editor@example.test');
        $this->grantPermissions($user, [
            EmployeePolicy::ABILITY_VIEW,
            EmployeePolicy::ABILITY_UPDATE,
        ]);

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('edit', ['record' => $employee]))
            ->assertOk()
            ->assertSee('Dupont')
            ->assertSee('jeanne.dupont@example.test');
    }

    public function test_edit_page_still_requires_update_permission_with_view(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $user = $this->makeUser('viewer@example.test');
        $this->grantPermissions($user, [EmployeePolicy::ABILITY_VIEW]);

        $this->assertTrue($user->can('view', $employee));
        $this->assertFalse($user->can('update', $employee));

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('edit', ['record' => $employee]))
            ->assertForbidden();
    }

    public function test_filament_bank_details_page_requires_bank_permission_even_with_general_view(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $user = $this->makeUser('viewer@example.test');
        $this->grantPermissions($user, [EmployeePolicy::ABILITY_VIEW]);

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('index'))
            ->assertOk();

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('view', ['record' => $employee]))
            ->assertOk();

        $this->actingAs($user);

        Livewire::test(ViewEmployee::class, [
            'record' => $employee->getKey(),
        ])->assertActionHidden('bankDetails');

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('bank-details', ['record' => $employee]))
            ->assertForbidden();

        $this->grantPermissions($user, [EmployeePolicy::ABILITY_VIEW_BANK_DETAILS]);

        $this->actingAs($user)
            ->get(EmployeeResource::getUrl('bank-details', ['record' => $employee]))
            ->assertOk();
    }

    public function test_bank_only_permission_does_not_grant_access_to_personal_data(): void
    {
        $actor = $this->makeUser();
        $this->grantAllEmployeePermissions($actor);
        $employee = $this->createEmployeeAs($actor);
        $bankViewer = $this->makeUser('bank-viewer@example.test');
        $this->grantPermissions($bankViewer, [
            EmployeePolicy::ABILITY_VIEW_BANK_DETAILS,
            EmployeePolicy::ABILITY_UPDATE_BANK_DETAILS,
        ]);

        $this->assertFalse($bankViewer->can('viewAny', Employee::class));
        $this->assertFalse($bankViewer->can('view', $employee));

        $this->actingAs($bankViewer)
            ->get(EmployeeResource::getUrl('index'))
            ->assertForbidden();

        $this->actingAs($bankViewer)
            ->get(EmployeeResource::getUrl('view', ['record' => $employee]))
            ->assertForbidden();

        $this->actingAs($bankViewer)
            ->get(EmployeeResource::getUrl('bank-details', ['record' => $employee]))
            ->assertOk();
    }
}

class EditEmployeeAuthorizationProbe extends EditEmployee
{
    public static bool $fillFormCalled = false;

    protected function fillForm(): void
    {
        static::$fillFormCalled = true;

        parent::fillForm();
    }
}
