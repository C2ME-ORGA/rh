<?php

namespace Tests\Feature\Filament;

use App\Domains\Employees\Filament\Resources\Employees\EmployeeResource;
use App\Domains\Employees\Filament\Resources\Employees\Pages\ListEmployees;
use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use App\Shared\Audit\Filament\Resources\AuditActivities\Pages\ListAuditActivities;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Filament\Resources\Permissions\Pages\ListPermissions;
use App\Shared\Authorization\Filament\Resources\Permissions\PermissionResource;
use App\Shared\Authorization\Filament\Resources\Roles\Pages\ListRoles;
use App\Shared\Authorization\Filament\Resources\Roles\RoleResource;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\Pages\ListUserRoleAssignments;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\UserRoleAssignmentResource;
use App\Support\Filament\PanelAccess;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Employees\EmployeeTestCase;

class FilamentResponsiveTablesTest extends EmployeeTestCase
{
    public function test_resource_titles_keep_french_sentence_case(): void
    {
        $this->assertSame('Salariés', EmployeeResource::getTitleCasePluralModelLabel());
        $this->assertSame('Profils', RoleResource::getTitleCasePluralModelLabel());
        $this->assertSame('Permissions', PermissionResource::getTitleCasePluralModelLabel());
        $this->assertSame('Attributions de profils', UserRoleAssignmentResource::getTitleCasePluralModelLabel());
        $this->assertSame("Journal d'audit", AuditActivityResource::getTitleCasePluralModelLabel());
    }

    public function test_admin_tables_keep_primary_columns_and_defer_secondary_ones_by_breakpoint(): void
    {
        $technicalAdmin = $this->makeUser('admin@example.test', SystemRole::TechnicalAdmin);

        $this->actingAs($technicalAdmin);
        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));

        $auditTable = Livewire::test(ListAuditActivities::class)
            ->assertOk()
            ->instance()
            ->getTable();

        $this->assertTrue($auditTable->isStackedOnMobile());

        foreach (['subject_type', 'subject_id', 'ip_address', 'correlation_id', 'event_uuid'] as $columnName) {
            $column = $auditTable->getColumn($columnName);

            $this->assertNotNull($column);
            $this->assertTrue($column->isToggleable());
            $this->assertTrue($column->isToggledHiddenByDefault());
        }

        $this->assertSame('xl', $auditTable->getColumn('actor_type')?->getVisibleFrom());
        $this->assertSame('xl', $auditTable->getColumn('actor')?->getVisibleFrom());
        $this->assertSame('xl', $auditTable->getColumn('failure_reason')?->getVisibleFrom());
        $this->assertNull($auditTable->getColumn('outcome')?->getVisibleFrom());

        $rolesTable = Livewire::test(ListRoles::class)
            ->assertOk()
            ->instance()
            ->getTable();

        $this->assertTrue($rolesTable->isStackedOnMobile());
        $this->assertSame('2xl', $rolesTable->getColumn('description')?->getVisibleFrom());
        $this->assertSame('xl', $rolesTable->getColumn('users_count')?->getVisibleFrom());

        $permissionsTable = Livewire::test(ListPermissions::class)
            ->assertOk()
            ->instance()
            ->getTable();

        $this->assertTrue($permissionsTable->isStackedOnMobile());
        $this->assertTrue($permissionsTable->getColumn('description')?->isToggledHiddenByDefault() ?? false);
        $this->assertSame('xl', $permissionsTable->getColumn('name')?->getVisibleFrom());
        $this->assertSame('xl', $permissionsTable->getColumn('domain')?->getVisibleFrom());
        $this->assertSame('xl', $permissionsTable->getColumn('is_sensitive')?->getVisibleFrom());
        $this->assertSame('2xl', $permissionsTable->getColumn('roles.name')?->getVisibleFrom());

        $assignmentsTable = Livewire::test(ListUserRoleAssignments::class)
            ->assertOk()
            ->instance()
            ->getTable();

        $this->assertTrue($assignmentsTable->isStackedOnMobile());
        $this->assertSame('2xl', $assignmentsTable->getColumn('employee.first_names')?->getVisibleFrom());
        $this->assertSame('xl', $assignmentsTable->getColumn('email')?->getVisibleFrom());
        $this->assertSame('2xl', $assignmentsTable->getColumn('role_type')?->getVisibleFrom());

        $employeeNumberColumn = $assignmentsTable->getColumn('employee.employee_number');

        $this->assertNotNull($employeeNumberColumn);
        $this->assertSame('xl', $employeeNumberColumn->getVisibleFrom());
        $this->assertStringContainsString(
            'c2me-hide-from-2xl',
            (string) ($employeeNumberColumn->getExtraCellAttributes()['class'] ?? ''),
        );
        $this->assertStringContainsString(
            'c2me-hide-from-2xl',
            (string) ($employeeNumberColumn->getExtraHeaderAttributes()['class'] ?? ''),
        );
    }

    public function test_employee_table_keeps_identity_columns_on_tablet_and_mobile(): void
    {
        $manager = $this->makeUser('manager@example.test', SystemRole::Management);

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));

        $table = Livewire::test(ListEmployees::class)
            ->assertOk()
            ->instance()
            ->getTable();

        $this->assertTrue($table->isStackedOnMobile());
        $this->assertSame('xl', $table->getColumn('usage_name')?->getVisibleFrom());
        $this->assertSame('xl', $table->getColumn('first_names')?->getVisibleFrom());
        $this->assertNull($table->getColumn('employee_number')?->getVisibleFrom());
        $this->assertNull($table->getColumn('birth_name')?->getVisibleFrom());
        $this->assertNull($table->getColumn('status')?->getVisibleFrom());
    }
}
