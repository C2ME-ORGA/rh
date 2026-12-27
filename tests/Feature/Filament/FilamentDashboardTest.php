<?php

namespace Tests\Feature\Filament;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile;
use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Filament\Widgets\EmployeeEstablishmentDistributionWidget;
use App\Domains\Employees\Filament\Widgets\EmployeeHeadcountWidget;
use App\Domains\Employees\Filament\Widgets\EmployeeSelfSummaryWidget;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Models\User;
use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use App\Shared\Audit\Filament\Widgets\AuditAvailabilityWidget;
use App\Shared\Audit\Filament\Widgets\AuditRecentActivityWidget;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Filament\Resources\Permissions\PermissionResource;
use App\Shared\Authorization\Filament\Resources\Roles\RoleResource;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\UserRoleAssignmentResource;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\Pages\AdminDashboard;
use App\Support\Filament\Pages\EmployeeDashboard;
use App\Support\Filament\PanelAccess;
use App\Support\Filament\PanelDefaults;
use App\Support\Filament\Widgets\AdminActionsPlaceholder;
use App\Support\Filament\Widgets\EmployeeActivityPlaceholder;
use App\Support\Filament\Widgets\EmployeeDocumentsPlaceholder;
use App\Support\Filament\Widgets\EmployeeRequestsPlaceholder;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();
        $this->seed(AuthorizationSeeder::class);
    }

    public function test_dashboard_access_matches_each_panel_profile_matrix(): void
    {
        $technicalAdmin = $this->userWithRole(SystemRole::TechnicalAdmin);
        $management = $this->userWithRole(SystemRole::Management, 'management@example.test');
        $employee = $this->userWithRole(SystemRole::Employee);

        $this->actingAs($technicalAdmin)
            ->get('/admin')
            ->assertOk();

        $this->actingAs($management)
            ->get('/admin')
            ->assertOk();

        $this->actingAs($employee)
            ->get('/admin')
            ->assertForbidden();

        $this->actingAs($employee)
            ->get('/employee')
            ->assertOk();

        $this->actingAs($technicalAdmin)
            ->get('/employee')
            ->assertForbidden();

        $this->actingAs($management)
            ->get('/employee')
            ->assertForbidden();
    }

    public function test_guests_are_redirected_to_each_dashboard_login(): void
    {
        $this->get('/admin')
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->get('/employee')
            ->assertRedirect(route('filament.employee.auth.login'));
    }

    public function test_dashboards_and_widgets_are_registered_in_their_respective_panels(): void
    {
        $admin = $this->panel(PanelAccess::ADMIN);
        $employee = $this->panel(PanelAccess::EMPLOYEE);

        $this->assertContains(AdminDashboard::class, $admin->getPages());
        $this->assertNotContains(EmployeeDashboard::class, $admin->getPages());
        $this->assertNotContains(Dashboard::class, $admin->getPages());

        $this->assertContains(EmployeeDashboard::class, $employee->getPages());
        $this->assertContains(EmployeeProfile::class, $employee->getPages());
        $this->assertNotContains(AdminDashboard::class, $employee->getPages());
        $this->assertNotContains(Dashboard::class, $employee->getPages());

        $this->assertContains(EmployeeResource::class, $admin->getResources());
        $this->assertContains(RoleResource::class, $admin->getResources());
        $this->assertContains(PermissionResource::class, $admin->getResources());
        $this->assertContains(UserRoleAssignmentResource::class, $admin->getResources());
        $this->assertContains(AuditActivityResource::class, $admin->getResources());
        $this->assertSame([], $employee->getResources());

        $adminWidgets = $this->widgetClasses($admin->getWidgets());
        $employeeWidgets = $this->widgetClasses($employee->getWidgets());

        foreach ([
            AccountWidget::class,
            FilamentInfoWidget::class,
            EmployeeHeadcountWidget::class,
            EmployeeEstablishmentDistributionWidget::class,
            AdminActionsPlaceholder::class,
            AuditRecentActivityWidget::class,
            AuditAvailabilityWidget::class,
        ] as $expectedAdminWidget) {
            $this->assertContains($expectedAdminWidget, $adminWidgets);
        }

        foreach ([
            EmployeeSelfSummaryWidget::class,
            EmployeeRequestsPlaceholder::class,
            EmployeeDocumentsPlaceholder::class,
            EmployeeActivityPlaceholder::class,
        ] as $employeeOnlyWidget) {
            $this->assertNotContains($employeeOnlyWidget, $adminWidgets);
        }

        foreach ([
            AccountWidget::class,
            EmployeeSelfSummaryWidget::class,
            EmployeeRequestsPlaceholder::class,
            EmployeeDocumentsPlaceholder::class,
            EmployeeActivityPlaceholder::class,
        ] as $expectedEmployeeWidget) {
            $this->assertContains($expectedEmployeeWidget, $employeeWidgets);
        }

        foreach ([
            FilamentInfoWidget::class,
            EmployeeHeadcountWidget::class,
            EmployeeEstablishmentDistributionWidget::class,
            AdminActionsPlaceholder::class,
            AuditRecentActivityWidget::class,
            AuditAvailabilityWidget::class,
        ] as $adminOnlyWidget) {
            $this->assertNotContains($adminOnlyWidget, $employeeWidgets);
        }

        $this->assertSame(array_values(array_unique($adminWidgets)), $adminWidgets);
        $this->assertSame(array_values(array_unique($employeeWidgets)), $employeeWidgets);
    }

    public function test_admin_dashboard_keeps_every_panel_widget_including_domain_discovery(): void
    {
        $admin = $this->panel(PanelAccess::ADMIN);

        $this->assertContains(
            str_replace(['/', '\\'], DIRECTORY_SEPARATOR, app_path('Domains/Employees/Filament/Resources')),
            $admin->getResourceDirectories(),
        );

        Filament::setCurrentPanel($admin);
        $this->actingAs($this->userWithRole(SystemRole::TechnicalAdmin));

        $component = Livewire::test(AdminDashboard::class)->assertOk();
        $page = $component->instance();

        $this->assertSame($this->widgetClasses($admin->getWidgets()), $this->widgetClasses($page->getWidgets()));
        $this->assertSame($admin->getWidgets(), $page->getWidgets());
    }

    public function test_employee_dashboard_keeps_its_panel_widgets_without_admin_widgets(): void
    {
        $employee = $this->panel(PanelAccess::EMPLOYEE);

        Filament::setCurrentPanel($employee);
        $this->actingAs($this->userWithRole(SystemRole::Employee));

        $component = Livewire::test(EmployeeDashboard::class)->assertOk();
        $page = $component->instance();

        $this->assertSame($this->widgetClasses($employee->getWidgets()), $this->widgetClasses($page->getWidgets()));
        $this->assertSame($employee->getWidgets(), $page->getWidgets());
    }

    public function test_admin_dashboard_displays_its_identity_and_explicit_unavailable_features(): void
    {
        $response = $this->actingAs($this->userWithRole(SystemRole::Management))
            ->get('/admin')
            ->assertOk()
            ->assertSee('Tableau de bord')
            ->assertSee('Vue d’ensemble de l’espace Administration')
            ->assertSee('Bienvenue dans votre espace de gestion')
            ->assertSee('À traiter')
            ->assertSee('Fonctionnalité non disponible')
            ->assertSee('Contrats')
            ->assertSee('Congés et absences')
            ->assertSee('Planning')
            ->assertSee('Pointages')
            ->assertSee('Déplacements')
            ->assertSee('Documents')
            ->assertSee('Préparation de paie')
            ->assertSee('fi-dashboard-hero-admin', false)
            ->assertSee('fi-dashboard-placeholder', false)
            ->assertSee('bg-c2me-primary/10', false)
            ->assertDontSee('fi-dashboard-hero-employee', false)
            ->assertDontSee('Mon espace salarié')
            ->assertDontSee('Mes informations')
            ->assertDontSee('Mes démarches')
            ->assertDontSee('Mes documents')
            ->assertDontSee('Mon activité')
            ->assertDontSee('0 €')
            ->assertDontSee('0 %')
            ->assertDontSee('Solde de congés')
            ->assertDontSee('fi-wi-stats-overview', false);

        $html = $response->getContent();

        $this->assertIsString($html);
        $this->assertSame(1, preg_match_all('/fi-account-widget(?![\w-])/', $html));
        $this->assertSame(1, preg_match_all('/fi-filament-info-widget(?![\w-])/', $html));
        $this->assertSame(1, preg_match_all('/fi-dashboard-placeholder(?![\w-])/', $html));
    }

    public function test_employee_dashboard_displays_its_identity_and_explicit_unavailable_features(): void
    {
        $response = $this->actingAs($this->userWithRole(SystemRole::Employee))
            ->get('/employee')
            ->assertOk()
            ->assertSee('Mon espace salarié')
            ->assertSee('Bienvenue dans votre espace personnel.')
            ->assertSee('Votre espace personnel, en un coup d’œil')
            ->assertSee('Mes démarches')
            ->assertSee('Mes documents')
            ->assertSee('Mon activité')
            ->assertSee('Mon dossier')
            ->assertSee('Fonctionnalité non disponible')
            ->assertSee('Contrats')
            ->assertSee('Congés et absences')
            ->assertSee('Planning')
            ->assertSee('Pointages')
            ->assertSee('Déplacements')
            ->assertSee('Documents')
            ->assertSee('Activité personnelle salarié')
            ->assertSee('fi-dashboard-hero-employee', false)
            ->assertSee('fi-dashboard-placeholder', false)
            ->assertSee('bg-c2me-secondary/10', false)
            ->assertDontSee('fi-dashboard-hero-admin', false)
            ->assertDontSee('Vue d’ensemble de l’espace Administration')
            ->assertDontSee('Synthèse générale')
            ->assertDontSee('À traiter')
            ->assertDontSee('Préparation de paie')
            ->assertDontSee('0 €')
            ->assertDontSee('0 %')
            ->assertDontSee('Solde de congés')
            ->assertDontSee('fi-wi-stats-overview', false);

        $html = $response->getContent();

        $this->assertIsString($html);
        $this->assertSame(1, preg_match_all('/fi-account-widget(?![\w-])/', $html));
        $this->assertSame(0, preg_match_all('/fi-filament-info-widget(?![\w-])/', $html));
        $this->assertSame(3, preg_match_all('/fi-dashboard-placeholder(?![\w-])/', $html));
    }

    public function test_dashboards_keep_c2me_theme_and_responsive_columns(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $this->assertSame(PanelDefaults::VITE_THEME, $this->panel($panelId)->getViteTheme());
            $this->assertTrue($this->panel($panelId)->hasDarkMode());
        }

        $admin = $this->panel(PanelAccess::ADMIN);
        Filament::setCurrentPanel($admin);
        $adminUser = $this->userWithRole(SystemRole::TechnicalAdmin);
        $this->actingAs($adminUser);
        $adminPage = Livewire::test(AdminDashboard::class)->assertOk()->instance();

        $this->assertSame(['default' => 1, 'md' => 2, 'xl' => 3], $adminPage->getColumns());

        $employee = $this->panel(PanelAccess::EMPLOYEE);
        Filament::setCurrentPanel($employee);
        $employeeUser = $this->userWithRole(SystemRole::Employee);
        $this->actingAs($employeeUser);
        $employeePage = Livewire::test(EmployeeDashboard::class)->assertOk()->instance();

        $this->assertSame(['default' => 1, 'md' => 2], $employeePage->getColumns());

        $this->actingAs($adminUser)
            ->get('/admin')
            ->assertOk()
            ->assertSee('--default-theme-mode: system;', false)
            ->assertSee('fi-theme-switcher', false);

        Auth::logout();
        $this->flushSession();

        $this->actingAs($employeeUser)
            ->get('/employee')
            ->assertOk()
            ->assertSee('--default-theme-mode: system;', false)
            ->assertSee('fi-theme-switcher', false);
    }

    public function test_employee_unavailable_placeholders_do_not_query_employees_or_render_personal_data(): void
    {
        $manager = $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $employeeUser = $this->userWithRole(SystemRole::Employee, 'employee@example.test');
        $employee = $this->createEmployeeFor($manager, [
            'birth_name' => 'DonneePersonnelleConfidentielle',
            'first_names' => 'PrenomPersonnelConfidentiel',
            'personal_email' => 'secret-personnel@example.test',
        ]);

        app(EmployeeAccountManager::class)->attach($employee, $employeeUser, $manager);

        $this->actingAs($employeeUser)
            ->get('/employee')
            ->assertOk()
            ->assertDontSee('DonneePersonnelleConfidentielle')
            ->assertDontSee('PrenomPersonnelConfidentiel')
            ->assertDontSee('secret-personnel@example.test');

        Filament::setCurrentPanel($this->panel(PanelAccess::EMPLOYEE));
        $this->actingAs($employeeUser);

        foreach ([
            EmployeeRequestsPlaceholder::class,
            EmployeeDocumentsPlaceholder::class,
            EmployeeActivityPlaceholder::class,
        ] as $placeholderClass) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            Livewire::test($placeholderClass)
                ->assertOk()
                ->assertSee('Fonctionnalité non disponible')
                ->assertDontSee('Emplacement réservé')
                ->assertDontSee('À venir');

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $employeeQueries = array_values(array_filter(
                $queries,
                fn (array $query): bool => str_contains(strtolower((string) $query['query']), 'employees'),
            ));

            $this->assertSame([], $employeeQueries, "Le placeholder {$placeholderClass} ne doit pas interroger les salariés.");
        }
    }

    private function panel(string $panelId): Panel
    {
        return app(PanelRegistry::class)->get($panelId);
    }

    /**
     * @param  array<int, string|WidgetConfiguration>  $widgets
     * @return list<string>
     */
    private function widgetClasses(array $widgets): array
    {
        return array_values(array_map(
            fn (string|WidgetConfiguration $widget): string => $widget instanceof WidgetConfiguration
                ? $widget->widget
                : $widget,
            $widgets,
        ));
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createEmployeeFor(User $manager, array $overrides = []): Employee
    {
        return app(CreateEmployee::class)->execute(array_replace([
            'birth_name' => 'Dupont',
            'usage_name' => null,
            'first_names' => 'Jeanne',
            'birth_date' => '1990-04-12',
            'birth_place' => 'Lyon',
            'address' => '10 rue de la République',
            'address_complement' => null,
            'postal_code' => '69001',
            'city' => 'Lyon',
            'country_code' => 'FR',
            'personal_phone' => '06 12 34 56 78',
            'personal_email' => 'jeanne.dupont@example.test',
            'marital_status' => 'Célibataire',
            'dependents_count' => 0,
            'company_entry_date' => '2026-01-05',
            'establishment_name' => null,
        ], $overrides), $manager);
    }
}
