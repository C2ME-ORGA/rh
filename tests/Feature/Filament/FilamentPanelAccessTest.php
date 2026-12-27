<?php

namespace Tests\Feature\Filament;

use App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\Pages\AdminDashboard;
use App\Support\Filament\Pages\EmployeeDashboard;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentPanelAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    public function test_admin_panel_allows_only_technical_admin_and_management_profiles(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::TechnicalAdmin))
            ->get('/admin')
            ->assertOk();

        $this->actingAs($this->userWithRole(SystemRole::Management, 'management@example.test'))
            ->get('/admin')
            ->assertOk();

        $this->actingAs($this->userWithRole(SystemRole::Employee))
            ->get('/admin')
            ->assertForbidden();

        $this->actingAs($this->userWithoutProfile())
            ->get('/admin')
            ->assertForbidden();

        $this->actingAs($this->userWithUnknownProfile())
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_employee_panel_allows_only_employee_profile(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Employee))
            ->get('/employee')
            ->assertOk();

        $this->actingAs($this->userWithRole(SystemRole::TechnicalAdmin))
            ->get('/employee')
            ->assertForbidden();

        $this->actingAs($this->userWithRole(SystemRole::Management))
            ->get('/employee')
            ->assertForbidden();

        $this->actingAs($this->userWithoutProfile())
            ->get('/employee')
            ->assertForbidden();

        $this->actingAs($this->userWithUnknownProfile())
            ->get('/employee')
            ->assertForbidden();
    }

    public function test_unauthenticated_users_are_redirected_to_each_panel_login(): void
    {
        $this->get('/admin')
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->get('/employee')
            ->assertRedirect(route('filament.employee.auth.login'));
    }

    public function test_users_cannot_cross_panel_boundaries_by_direct_url(): void
    {
        $employee = $this->userWithRole(SystemRole::Employee);
        $management = $this->userWithRole(SystemRole::Management, 'management@example.test');
        $technicalAdmin = $this->userWithRole(SystemRole::TechnicalAdmin);

        $this->actingAs($employee)
            ->get('/admin/employees')
            ->assertForbidden();

        $this->actingAs($management)
            ->get('/employee')
            ->assertForbidden();

        $this->actingAs($technicalAdmin)
            ->get('/employee')
            ->assertForbidden();
    }

    public function test_unknown_panel_id_is_refused_for_every_profile(): void
    {
        $unknownPanel = Panel::make()->id('unknown');

        $this->assertFalse($this->userWithRole(SystemRole::TechnicalAdmin)->canAccessPanel($unknownPanel));
        $this->assertFalse($this->userWithRole(SystemRole::Management)->canAccessPanel($unknownPanel));
        $this->assertFalse($this->userWithRole(SystemRole::Employee)->canAccessPanel($unknownPanel));
        $this->assertFalse($this->userWithoutProfile()->canAccessPanel($unknownPanel));
        $this->assertFalse($this->userWithUnknownProfile()->canAccessPanel($unknownPanel));
    }

    public function test_panels_have_distinct_configuration_and_admin_resources_are_not_exposed_to_employee_panel(): void
    {
        $registry = app(PanelRegistry::class);
        $admin = $registry->get(PanelAccess::ADMIN);
        $employee = $registry->get(PanelAccess::EMPLOYEE);

        $this->assertSame('admin', $admin->getId());
        $this->assertSame('admin', $admin->getPath());
        $this->assertTrue($admin->isDefault());

        $this->assertSame('employee', $employee->getId());
        $this->assertSame('employee', $employee->getPath());
        $this->assertFalse($employee->isDefault());

        $this->assertContains(EmployeeResource::class, $admin->getResources());
        $this->assertContains(AdminDashboard::class, $admin->getPages());
        $this->assertContains(AccountWidget::class, $admin->getWidgets());
        $this->assertContains(FilamentInfoWidget::class, $admin->getWidgets());

        $this->assertNotContains(EmployeeResource::class, $employee->getResources());
        $this->assertSame([], $employee->getResources());
        $this->assertContains(EmployeeDashboard::class, $employee->getPages());
        $this->assertContains(EmployeeProfile::class, $employee->getPages());
        $this->assertContains(AccountWidget::class, $employee->getWidgets());
        $this->assertNotContains(FilamentInfoWidget::class, $employee->getWidgets());
        $this->assertNotContains(EmployeeResource::class, $employee->getPages());

        $this->assertTrue(Route::has('filament.admin.resources.employees.index'));
        $this->assertFalse(Route::has('filament.employee.resources.employees.index'));
    }

    public function test_login_to_admin_panel_rejects_employee_profile(): void
    {
        $employee = $this->userWithRole(SystemRole::Employee);

        Filament::setCurrentPanel(app(PanelRegistry::class)->get(PanelAccess::ADMIN));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $employee->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
    }

    public function test_login_to_employee_panel_rejects_management_profile(): void
    {
        $management = $this->userWithRole(SystemRole::Management);

        Filament::setCurrentPanel(app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $management->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
    }

    public function test_login_to_each_panel_accepts_authorized_profile(): void
    {
        $management = $this->userWithRole(SystemRole::Management);

        Filament::setCurrentPanel(app(PanelRegistry::class)->get(PanelAccess::ADMIN));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $management->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($management);

        Auth::logout();
        $this->flushSession();

        $employee = $this->userWithRole(SystemRole::Employee);

        Filament::setCurrentPanel(app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $employee->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($employee);
    }

    private function userWithRole(SystemRole $role, ?string $email = null): User
    {
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();
        $user = User::factory()->create([
            'email' => $email ?? $role->value.'@example.test',
        ]);

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }

    private function userWithoutProfile(): User
    {
        return User::factory()->create([
            'email' => 'without-role@example.test',
        ]);
    }

    private function userWithUnknownProfile(): User
    {
        $role = Role::query()->create([
            'code' => 'unknown_profile',
            'name' => 'Profil inconnu',
            'is_system' => false,
        ]);

        $user = User::factory()->create([
            'email' => 'unknown-role@example.test',
        ]);

        $user->role()->associate($role);
        $user->save();

        return $user;
    }
}
