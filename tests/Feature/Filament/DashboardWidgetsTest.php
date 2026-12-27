<?php

namespace Tests\Feature\Filament;

use App\Domains\Employees\Actions\DeactivateEmployee;
use App\Domains\Employees\Data\EmployeeEstablishmentCountData;
use App\Domains\Employees\Data\EmployeeSelfSummaryData;
use App\Domains\Employees\Data\EmployeeWorkforceSummaryData;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Filament\Widgets\EmployeeEstablishmentDistributionWidget;
use App\Domains\Employees\Filament\Widgets\EmployeeHeadcountWidget;
use App\Domains\Employees\Filament\Widgets\EmployeeSelfSummaryWidget;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Domains\Employees\Services\EmployeeSelfProfileReader;
use App\Domains\Employees\Services\EmployeeWorkforceReader;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Filament\Widgets\AuditAvailabilityWidget;
use App\Shared\Audit\Filament\Widgets\AuditRecentActivityWidget;
use App\Shared\Audit\Services\AuditDiagnosticsService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\PanelAccess;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Employees\EmployeeTestCase;

class DashboardWidgetsTest extends EmployeeTestCase
{
    public function test_employee_workforce_reader_returns_exact_aggregates_and_handles_unset_establishments(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $lyon = $this->createEmployeeAs($manager, ['establishment_name' => 'Lyon']);
        $paris = $this->createEmployeeAs($manager, ['establishment_name' => 'Paris']);
        $unset = $this->createEmployeeAs($manager, ['establishment_name' => null]);
        $blank = $this->createEmployeeAs($manager, ['establishment_name' => '']);
        $deactivated = $this->createEmployeeAs($manager, ['establishment_name' => 'Lyon']);

        app(DeactivateEmployee::class)->execute($deactivated, $manager);

        Employee::query()->whereKey($blank->getKey())->update(['establishment_name' => '   ']);

        $reader = app(EmployeeWorkforceReader::class);
        $summary = $reader->summary($manager);
        $distribution = $reader->distributionByEstablishment($manager);

        $this->assertEquals(new EmployeeWorkforceSummaryData(
            totalCount: 5,
            activeCount: 4,
            inactiveCount: 1,
        ), $summary);

        $this->assertEquals([
            new EmployeeEstablishmentCountData(establishmentName: 'Lyon', employeeCount: 2),
            new EmployeeEstablishmentCountData(establishmentName: 'Paris', employeeCount: 1),
            new EmployeeEstablishmentCountData(establishmentName: null, employeeCount: 2),
        ], $distribution);

        $this->assertSame('Lyon', $lyon->fresh()?->establishment_name);
        $this->assertSame('Paris', $paris->fresh()?->establishment_name);
        $this->assertNull($unset->fresh()?->establishment_name);
        $this->assertSame('   ', $blank->fresh()?->establishment_name);
    }

    public function test_management_sees_headcount_and_distribution_but_not_audit_widgets(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $lyon = $this->createEmployeeAs($manager, ['establishment_name' => 'Lyon']);
        $this->createEmployeeAs($manager, ['establishment_name' => 'Paris']);
        $this->createEmployeeAs($manager, ['establishment_name' => null]);
        $inactive = $this->createEmployeeAs($manager, ['establishment_name' => 'Lyon']);

        app(DeactivateEmployee::class)->execute($inactive, $manager);

        $this->actingAs($manager);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        $this->assertTrue(EmployeeHeadcountWidget::canView());
        $this->assertTrue(EmployeeEstablishmentDistributionWidget::canView());
        $this->assertFalse(EmployeeSelfSummaryWidget::canView());
        $this->assertFalse(AuditRecentActivityWidget::canView());
        $this->assertFalse(AuditAvailabilityWidget::canView());

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(EmployeeHeadcountWidget::class)
            ->assertOk()
            ->assertSeeText('Synthèse des effectifs')
            ->assertSeeText('Effectif total')
            ->assertSeeText('4')
            ->assertSeeText('Actifs')
            ->assertSeeText('3')
            ->assertSeeText('Inactifs')
            ->assertSeeText('1');

        $this->assertCount(1, $this->employeeQueries());
        $this->assertSame([], $this->bankDetailsQueries());

        DB::flushQueryLog();

        Livewire::test(EmployeeEstablishmentDistributionWidget::class)
            ->assertOk()
            ->assertSeeText('Répartition par établissement')
            ->assertSeeText('Lyon')
            ->assertSeeText('Paris')
            ->assertSeeText('Non renseigné')
            ->assertSeeText('2');

        $this->assertCount(1, $this->employeeQueries());
        $this->assertSame([], $this->bankDetailsQueries());
        DB::disableQueryLog();

        Livewire::test(EmployeeSelfSummaryWidget::class)->assertForbidden();
        Livewire::test(AuditRecentActivityWidget::class)->assertForbidden();
        Livewire::test(AuditAvailabilityWidget::class)->assertForbidden();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('Activité récente Audit')
            ->assertDontSee('Disponibilité Audit');

        $this->assertSame([], $this->activityLogQueries());

        DB::disableQueryLog();

        $this->assertSame('Lyon', $lyon->fresh()?->establishment_name);
    }

    public function test_management_without_employees_view_permission_gets_no_indicator_and_no_employee_query(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $this->createEmployeeAs($manager, ['establishment_name' => 'Lyon']);
        $this->removePermission('management', 'employees.view');

        $this->actingAs($manager);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        $this->assertFalse(EmployeeHeadcountWidget::canView());
        $this->assertFalse(EmployeeEstablishmentDistributionWidget::canView());
        $this->assertFalse(AuditRecentActivityWidget::canView());

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(EmployeeHeadcountWidget::class)->assertForbidden();
        Livewire::test(EmployeeEstablishmentDistributionWidget::class)->assertForbidden();

        $this->assertSame([], $this->employeeQueries());

        DB::flushQueryLog();

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('Synthèse des effectifs')
            ->assertDontSee('Répartition par établissement');

        $this->assertSame([], $this->employeeQueries());
        $this->assertSame([], $this->activityLogQueries());

        DB::disableQueryLog();
    }

    public function test_technical_admin_gets_audit_widgets_and_never_employee_indicators(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $this->createEmployeeAs($manager, ['establishment_name' => 'Lyon']);
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);

        $this->actingAs($technicalAdmin);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        $this->assertFalse(EmployeeHeadcountWidget::canView());
        $this->assertFalse(EmployeeEstablishmentDistributionWidget::canView());
        $this->assertFalse(EmployeeSelfSummaryWidget::canView());
        $this->assertTrue(AuditRecentActivityWidget::canView());
        $this->assertTrue(AuditAvailabilityWidget::canView());

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(EmployeeHeadcountWidget::class)->assertForbidden();
        Livewire::test(EmployeeEstablishmentDistributionWidget::class)->assertForbidden();
        Livewire::test(EmployeeSelfSummaryWidget::class)->assertForbidden();

        $this->assertSame([], $this->employeeQueries());

        DB::flushQueryLog();

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('Synthèse des effectifs')
            ->assertDontSee('Répartition par établissement');

        $this->assertSame([], $this->employeeQueries());
        DB::disableQueryLog();
    }

    public function test_workforce_widgets_show_explicit_empty_states_without_zero_counters(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $this->actingAs($manager);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        Livewire::test(EmployeeHeadcountWidget::class)
            ->assertOk()
            ->assertSeeText('Aucun salarié enregistré dans le périmètre autorisé.')
            ->assertDontSeeText('Effectif total')
            ->assertDontSeeText('Actifs')
            ->assertDontSeeText('Inactifs');

        Livewire::test(EmployeeEstablishmentDistributionWidget::class)
            ->assertOk()
            ->assertSeeText('Aucun salarié enregistré dans le périmètre autorisé.')
            ->assertDontSeeText('Non renseigné');
    }

    public function test_workforce_widgets_show_technical_error_state_distinct_from_empty_state(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $this->actingAs($manager);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        Schema::rename('employees', 'employees_unavailable_for_dashboard_test');

        try {
            Livewire::test(EmployeeHeadcountWidget::class)
                ->assertOk()
                ->assertSeeText('Impossible de charger la synthèse des effectifs pour le moment.')
                ->assertDontSeeText('Aucun salarié enregistré dans le périmètre autorisé.')
                ->assertDontSeeText('Effectif total');

            Livewire::test(EmployeeEstablishmentDistributionWidget::class)
                ->assertOk()
                ->assertSeeText('Impossible de charger la répartition par établissement pour le moment.')
                ->assertDontSeeText('Aucun salarié enregistré dans le périmètre autorisé.');
        } finally {
            Schema::rename('employees_unavailable_for_dashboard_test', 'employees');
        }
    }

    public function test_employee_self_summary_is_strictly_scoped_and_never_reads_bank_details(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employeeA = $this->createEmployeeAs($manager, [
            'birth_name' => 'Alpha',
            'first_names' => 'Alice',
            'personal_email' => 'alice@example.test',
            'company_entry_date' => '2026-01-05',
            'establishment_name' => 'Siège',
        ]);
        $employeeB = $this->createEmployeeAs($manager, [
            'birth_name' => 'Beta',
            'first_names' => 'Bob',
            'personal_email' => 'bob@example.test',
            'company_entry_date' => '2025-06-01',
            'establishment_name' => 'Agence',
        ]);
        $userA = $this->linkEmployeeUser($employeeA, 'employee-a@example.test', $manager);
        $userB = $this->linkEmployeeUser($employeeB, 'employee-b@example.test', $manager);

        $employeeA->bankDetails()->create([
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ]);
        $employeeB->bankDetails()->create([
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ]);

        $this->actingAs($userA);
        Filament::setCurrentPanel($this->panel(PanelAccess::EMPLOYEE));

        $this->assertTrue(EmployeeSelfSummaryWidget::canView());
        $this->assertFalse(EmployeeHeadcountWidget::canView());
        $this->assertFalse(EmployeeEstablishmentDistributionWidget::canView());
        $this->assertFalse(AuditRecentActivityWidget::canView());

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            Livewire::withQueryParams([
                'employee_id' => $employeeB->getKey(),
                'record' => $employeeB->getKey(),
            ])->test(EmployeeSelfSummaryWidget::class)
                ->assertOk()
                ->assertSeeText('Mon dossier salarié')
                ->assertSeeText('0001')
                ->assertSeeText('Actif')
                ->assertSeeText('Siège')
                ->assertSeeText('05/01/2026')
                ->assertSeeText('Ouvrir mon dossier')
                ->assertSee(route('filament.employee.pages.mon-dossier'), false)
                ->assertDontSeeText('0002')
                ->assertDontSeeText('Beta')
                ->assertDontSeeText('Agence')
                ->assertDontSeeText('01/06/2025')
                ->assertDontSeeText('FR7630006000011234567890189')
                ->assertDontSeeText('AGRIFRPP')
                ->assertDontSeeText('DE89370400440532013000')
                ->assertDontSeeText('COBADEFFXXX');
        } finally {
            Livewire::withQueryParams([]);
        }

        $this->assertCount(1, $this->employeeQueries());
        $this->assertSame([], $this->bankDetailsQueries());

        foreach ($this->employeeQueries() as $query) {
            $this->assertStringContainsString('user_id', strtolower((string) $query['query']));
        }

        $this->assertSame($employeeA->getKey(), Employee::query()->where('user_id', $userA->getKey())->value('id'));
        $this->assertSame($employeeB->getKey(), Employee::query()->where('user_id', $userB->getKey())->value('id'));

        DB::disableQueryLog();
    }

    public function test_employee_self_summary_empty_state_when_no_record_is_associated(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $this->createEmployeeAs($manager, [
            'birth_name' => 'SecretManagerRecord',
            'establishment_name' => 'Confidentiel',
        ]);
        $unlinkedEmployee = $this->makeUser('unlinked@example.test', SystemRole::Employee);

        $this->actingAs($unlinkedEmployee);
        Filament::setCurrentPanel($this->panel(PanelAccess::EMPLOYEE));

        Livewire::test(EmployeeSelfSummaryWidget::class)
            ->assertOk()
            ->assertSeeText('Aucun dossier salarié n’est associé à votre compte.')
            ->assertSeeText('Ouvrir mon dossier')
            ->assertDontSeeText('0001')
            ->assertDontSeeText('SecretManagerRecord')
            ->assertDontSeeText('Confidentiel');
    }

    public function test_employee_self_summary_without_permission_is_hidden_and_never_queries_employees(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager, ['establishment_name' => 'Siège']);
        $employeeUser = $this->linkEmployeeUser($employee, 'employee@example.test', $manager);
        $this->removePermission('employee', 'employees.self.view');

        $this->actingAs($employeeUser);
        Filament::setCurrentPanel($this->panel(PanelAccess::EMPLOYEE));

        $this->assertFalse(EmployeeSelfSummaryWidget::canView());

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(EmployeeSelfSummaryWidget::class)->assertForbidden();

        $this->assertSame([], $this->employeeQueries());

        DB::flushQueryLog();

        $this->get('/employee')
            ->assertOk()
            ->assertDontSee('Mon dossier salarié');

        $this->assertSame([], $this->employeeQueries());
        $this->assertSame([], $this->bankDetailsQueries());

        DB::disableQueryLog();
    }

    public function test_employee_self_summary_error_state_is_distinct_from_empty_state(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $employeeUser = $this->linkEmployeeUser($employee, 'employee@example.test', $manager);

        $this->actingAs($employeeUser);
        Filament::setCurrentPanel($this->panel(PanelAccess::EMPLOYEE));

        Schema::rename('employees', 'employees_unavailable_for_self_summary_test');

        try {
            Livewire::test(EmployeeSelfSummaryWidget::class)
                ->assertOk()
                ->assertSeeText('Impossible de charger le résumé de votre dossier pour le moment.')
                ->assertDontSeeText('Aucun dossier salarié n’est associé à votre compte.');
        } finally {
            Schema::rename('employees_unavailable_for_self_summary_test', 'employees');
        }
    }

    public function test_employee_self_profile_reader_requires_permission_and_returns_summary_dto(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager, [
            'establishment_name' => 'Siège',
            'company_entry_date' => '2026-01-05',
        ]);
        $employeeUser = $this->linkEmployeeUser($employee, 'employee@example.test', $manager);
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $reader = app(EmployeeSelfProfileReader::class);

        $summary = $reader->summaryForUser($employeeUser);

        $this->assertEquals(new EmployeeSelfSummaryData(
            employeeNumber: $employee->employee_number,
            status: EmployeeStatus::Active,
            establishmentName: 'Siège',
            companyEntryDate: CarbonImmutable::parse('2026-01-05'),
        ), $summary);

        foreach ([$manager, $technicalAdmin] as $unauthorizedUser) {
            try {
                $reader->findForUser($unauthorizedUser);
                $this->fail('La lecture du dossier personnel aurait dû être refusée.');
            } catch (AuthorizationException) {
                // Refus attendu.
            }
        }
    }

    public function test_technical_admin_sees_safe_recent_audit_activity_and_never_identifiers_or_bank_data(): void
    {
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager, ['establishment_name' => 'Siège']);
        $employee->bankDetails()->create([
            'iban' => 'FR7630006000011234567890189',
            'bic' => 'AGRIFRPP',
        ]);

        $events = [];
        $actions = [
            'employees.created',
            'employees.updated',
            'employees.deactivated',
            'authorization.role-assigned',
            'authentication.login-succeeded',
            'audit.probe',
        ];

        foreach ($actions as $index => $action) {
            $event = $this->recordAuditEvent(
                action: $action,
                actorType: $action === 'authentication.login-succeeded'
                    ? AuditActorType::System
                    : AuditActorType::User,
                actorId: $action === 'authentication.login-succeeded'
                    ? null
                    : (int) $technicalAdmin->getKey(),
                outcome: $action === 'employees.deactivated'
                    ? AuditOutcome::Failure
                    : AuditOutcome::Success,
                failureReason: $action === 'employees.deactivated'
                    ? AuditFailureReason::OperationFailed
                    : null,
                occurredAt: CarbonImmutable::now()->subMinutes(10 - $index),
                properties: [
                    'source' => 'cli',
                    'operation' => 'export',
                    'document_type' => 'contract',
                ],
            );
            $events[] = $event;
        }

        $newestEvents = array_reverse(array_slice($events, 1));
        $oldestEvent = $events[0];

        $this->actingAs($technicalAdmin);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        $this->assertTrue(AuditRecentActivityWidget::canView());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $component = Livewire::test(AuditRecentActivityWidget::class)
            ->assertOk()
            ->assertSeeText('Activité récente Audit')
            ->assertSeeText('Consulter le journal d’audit')
            ->assertSee(route('filament.admin.resources.audit-events.index'), false)
            ->assertSeeText('Succès')
            ->assertSeeText('Échec')
            ->assertSeeText('Utilisateur')
            ->assertSeeText('Système')
            ->assertDontSeeText($oldestEvent->action)
            ->assertDontSeeText('FR7630006000011234567890189')
            ->assertDontSeeText('AGRIFRPP')
            ->assertDontSeeText('192.0.2.10')
            ->assertDontSeeText('cli')
            ->assertDontSeeText('export')
            ->assertDontSeeText('contract');

        foreach ($newestEvents as $event) {
            $component->assertSeeText($event->action);
            $component->assertDontSeeText($event->eventUuid);
            $component->assertDontSeeText('Utilisateur #'.$technicalAdmin->getKey());
        }

        $this->assertGreaterThanOrEqual(2, count($this->activityLogQueries()));
        $this->assertSame([], $this->employeeQueries());
        $this->assertSame([], $this->bankDetailsQueries());

        DB::disableQueryLog();
    }

    public function test_recent_audit_activity_empty_and_error_states_are_explicit(): void
    {
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $this->actingAs($technicalAdmin);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        Livewire::test(AuditRecentActivityWidget::class)
            ->assertOk()
            ->assertSeeText('Aucun événement Audit enregistré.')
            ->assertDontSeeText('Impossible de charger l’activité récente Audit pour le moment.');

        Schema::rename('activity_log', 'activity_log_unavailable_for_dashboard_test');

        try {
            Livewire::test(AuditRecentActivityWidget::class)
                ->assertOk()
                ->assertSeeText('Impossible de charger l’activité récente Audit pour le moment.')
                ->assertDontSeeText('Aucun événement Audit enregistré.');
        } finally {
            Schema::rename('activity_log_unavailable_for_dashboard_test', 'activity_log');
        }
    }

    public function test_audit_widgets_are_reserved_to_technical_admin(): void
    {
        $management = $this->makeUser(role: SystemRole::Management);
        $employee = $this->makeUser('employee@example.test', SystemRole::Employee);

        foreach ([$management, $employee] as $user) {
            $this->actingAs($user);
            Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

            $this->assertFalse(AuditRecentActivityWidget::canView());
            $this->assertFalse(AuditAvailabilityWidget::canView());

            Livewire::test(AuditRecentActivityWidget::class)->assertForbidden();
            Livewire::test(AuditAvailabilityWidget::class)->assertForbidden();
        }
    }

    public function test_audit_availability_widget_shows_only_safe_status_labels_and_degraded_state(): void
    {
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $this->actingAs($technicalAdmin);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        config()->set([
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => ['ops@example.test'],
            'mail.from.address' => 'alerts@example.test',
            'database.connections.sqlite.password' => 'database-secret-must-not-leak',
            'mail.mailers.smtp.password' => 'smtp-secret-must-not-leak',
        ]);

        Livewire::test(AuditAvailabilityWidget::class)
            ->assertOk()
            ->assertSeeText('Disponibilité Audit')
            ->assertSeeText('État général')
            ->assertSeeText('Opérationnel')
            ->assertSeeText('Connexion base de données')
            ->assertSeeText('Stockage Audit')
            ->assertSeeText('Lecture des événements Audit')
            ->assertSeeText('Store de déduplication')
            ->assertSeeText('Configuration des alertes')
            ->assertSeeText('Configuration du mailer d’alerte')
            ->assertSeeText('Destinataires des alertes')
            ->assertDontSeeText('database-secret-must-not-leak')
            ->assertDontSeeText('smtp-secret-must-not-leak')
            ->assertDontSeeText('ops@example.test');

        config()->set('audit.alerts.dedup_store', 'missing_audit_store');

        Livewire::test(AuditAvailabilityWidget::class)
            ->assertOk()
            ->assertSeeText('Dégradé')
            ->assertSeeText('ÉCHEC')
            ->assertDontSeeText('missing_audit_store');
    }

    public function test_audit_availability_widget_shows_technical_error_state_distinct_from_empty_state(): void
    {
        $technicalAdmin = $this->makeUser('technical@example.test', SystemRole::TechnicalAdmin);
        $this->actingAs($technicalAdmin);
        Filament::setCurrentPanel($this->panel(PanelAccess::ADMIN));

        $this->app->bind(
            AuditDiagnosticsService::class,
            fn (): never => throw new \RuntimeException('Diagnostic technique indisponible.'),
        );

        Livewire::test(AuditAvailabilityWidget::class)
            ->assertOk()
            ->assertSeeText('Impossible de charger les contrôles de disponibilité Audit pour le moment.')
            ->assertDontSeeText('Aucun contrôle de disponibilité Audit n’est disponible.');
    }

    public function test_dashboard_widgets_use_native_lazy_loading_without_polling(): void
    {
        foreach ([
            EmployeeHeadcountWidget::class,
            EmployeeEstablishmentDistributionWidget::class,
            EmployeeSelfSummaryWidget::class,
            AuditRecentActivityWidget::class,
            AuditAvailabilityWidget::class,
        ] as $widgetClass) {
            $this->assertTrue($widgetClass::isLazyLoaded(), "{$widgetClass} doit utiliser le chargement natif Filament.");
            $this->assertFalse(
                method_exists($widgetClass, 'getPollingInterval'),
                "{$widgetClass} ne doit pas activer de polling.",
            );
        }
    }

    public function test_audit_widgets_do_not_access_spatie_or_activity_log_directly(): void
    {
        foreach ([
            AuditRecentActivityWidget::class => 'AuditEventReader',
            AuditAvailabilityWidget::class => 'AuditDiagnosticsService',
        ] as $widgetClass => $expectedService) {
            $reflection = new \ReflectionClass($widgetClass);
            $source = file_get_contents((string) $reflection->getFileName());

            $this->assertIsString($source);
            $this->assertStringContainsString($expectedService, $source);
            $this->assertStringNotContainsString('Spatie\\Activitylog', $source);
            $this->assertStringNotContainsString('activity_log', $source);
            $this->assertStringNotContainsString('AuditActivity::query', $source);
            $this->assertStringNotContainsString('DB::table', $source);
        }
    }

    private function panel(string $panelId): Panel
    {
        return app(PanelRegistry::class)->get($panelId);
    }

    private function removePermission(string $roleCode, string $permissionCode): void
    {
        $role = Role::query()->where('code', $roleCode)->firstOrFail();
        $permission = Permission::query()->where('code', $permissionCode)->firstOrFail();

        $role->permissions()->detach($permission);
        Auth::forgetGuards();
    }

    private function linkEmployeeUser(Employee $employee, string $email, User $manager): User
    {
        $user = $this->makeUser($email, SystemRole::Employee);
        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);
        $employee->refresh();
        $user->refresh();

        return $user;
    }

    /**
     * @param  array<string, scalar|null>  $properties
     */
    private function recordAuditEvent(
        string $action,
        AuditActorType $actorType,
        ?int $actorId,
        AuditOutcome $outcome,
        ?AuditFailureReason $failureReason,
        CarbonImmutable $occurredAt,
        array $properties,
    ): AuditEventData {
        $event = new AuditEventData(
            action: $action,
            actorType: $actorType,
            actorId: $actorId,
            outcome: $outcome,
            failureReason: $failureReason,
            ipAddress: '192.0.2.10',
            occurredAt: $occurredAt,
            properties: $properties,
        );

        app(AuditLogger::class)->record($event);

        return $event;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function employeeQueries(): array
    {
        return array_values(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains(strtolower((string) $query['query']), 'from "employees"'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bankDetailsQueries(): array
    {
        return array_values(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains(strtolower((string) $query['query']), 'employee_bank_details'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activityLogQueries(): array
    {
        return array_values(array_filter(
            DB::getQueryLog(),
            fn (array $query): bool => str_contains(strtolower((string) $query['query']), 'activity_log'),
        ));
    }
}
