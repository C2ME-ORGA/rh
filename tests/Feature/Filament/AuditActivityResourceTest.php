<?php

namespace Tests\Feature\Filament;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use App\Shared\Audit\Filament\Resources\AuditActivities\Pages\ListAuditActivities;
use App\Shared\Audit\Filament\Resources\AuditActivities\Pages\ViewAuditActivity;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\PanelAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class AuditActivityResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));
    }

    public function test_audit_resource_is_registered_only_in_admin_panel(): void
    {
        $adminPanel = app(PanelRegistry::class)->get(PanelAccess::ADMIN);
        $employeePanel = app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE);

        $this->assertContains(AuditActivityResource::class, $adminPanel->getResources());
        $this->assertNotContains(AuditActivityResource::class, $employeePanel->getResources());

        $this->assertTrue(Route::has('filament.admin.resources.audit-events.index'));
        $this->assertTrue(Route::has('filament.admin.resources.audit-events.view'));
        $this->assertFalse(Route::has('filament.employee.resources.audit-events.index'));
        $this->assertFalse(Route::has('filament.employee.resources.audit-events.view'));

        $this->assertSame(['index', 'view'], array_keys(AuditActivityResource::getPages()));
        $this->assertArrayHasKey('causerUser', AuditActivityResource::getEloquentQuery()->getEagerLoads());
    }

    public function test_technical_admin_can_consult_audit_events_and_details(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $actor = User::factory()->create(['name' => 'Alice Martin']);
        $correlationId = (string) Str::uuid();

        $event = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::User,
            actorId: (int) $actor->getKey(),
            subjectType: User::class,
            subjectId: (int) $actor->getKey(),
            ipAddress: '192.0.2.10',
            correlationId: $correlationId,
            properties: [
                'source' => 'api',
                'operation' => 'create',
                'document_type' => 'contract',
            ],
        );

        $this->actingAs($admin)
            ->get(route('filament.admin.resources.audit-events.index'))
            ->assertOk()
            ->assertSee("Journal d'audit")
            ->assertSee('user.created')
            ->assertSee('Alice Martin (#'.$actor->getKey().')')
            ->assertSee('Succès');

        $this->actingAs($admin)
            ->get(route('filament.admin.resources.audit-events.view', ['record' => $event->getKey()]))
            ->assertOk()
            ->assertSee($event->event_uuid)
            ->assertSee($correlationId)
            ->assertSee('user.created')
            ->assertSee('Alice Martin (#'.$actor->getKey().')')
            ->assertSee(User::class)
            ->assertSee((string) $actor->getKey())
            ->assertSee('192.0.2.10')
            ->assertSee('source : api')
            ->assertSee('operation : create')
            ->assertSee('document_type : contract')
            ->assertDontSee('attribute_changes');

        Livewire::test(ListAuditActivities::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$event])
            ->assertTableColumnExists('created_at')
            ->assertTableColumnExists('description')
            ->assertTableColumnExists('actor_type')
            ->assertTableColumnExists('actor')
            ->assertTableColumnExists('subject_type')
            ->assertTableColumnExists('subject_id')
            ->assertTableColumnExists('outcome')
            ->assertTableColumnExists('failure_reason')
            ->assertTableColumnExists('ip_address')
            ->assertTableColumnExists('correlation_id')
            ->assertTableColumnExists('event_uuid')
            ->assertTableColumnStateSet('description', 'user.created', $event)
            ->assertTableColumnStateSet('actor_type', 'user', $event)
            ->assertTableColumnFormattedStateSet('actor_type', 'Utilisateur', $event)
            ->assertTableColumnStateSet('actor', 'Alice Martin (#'.$actor->getKey().')', $event)
            ->assertTableColumnStateSet('subject_type', User::class, $event)
            ->assertTableColumnStateSet('subject_id', $actor->getKey(), $event)
            ->assertTableColumnStateSet('outcome', 'success', $event)
            ->assertTableColumnFormattedStateSet('outcome', 'Succès', $event)
            ->assertTableColumnStateSet('ip_address', '192.0.2.10', $event)
            ->assertTableColumnStateSet('correlation_id', $correlationId, $event)
            ->assertTableColumnStateSet('event_uuid', $event->event_uuid, $event);

        Livewire::test(ViewAuditActivity::class, ['record' => $event->getKey()])
            ->assertOk()
            ->assertSee($event->event_uuid)
            ->assertSee('source : api')
            ->assertSee('operation : create')
            ->assertSee('document_type : contract');
    }

    public function test_system_anonymous_deleted_actors_and_missing_resources_are_displayed_safely(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $systemEvent = $this->recordEvent(
            action: 'system.synchronized',
            actorType: AuditActorType::System,
            outcome: AuditOutcome::Failure,
            failureReason: AuditFailureReason::OperationFailed,
        );
        $anonymousEvent = $this->recordEvent(
            action: 'authentication.login_failed',
            actorType: AuditActorType::Anonymous,
        );
        $deletedActorEvent = $this->recordEvent(
            action: 'user.updated',
            actorType: AuditActorType::User,
            actorId: 999999,
        );

        $this->actingAs($admin);

        Livewire::test(ListAuditActivities::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$systemEvent, $anonymousEvent, $deletedActorEvent])
            ->assertTableColumnStateSet('actor_type', 'system', $systemEvent)
            ->assertTableColumnFormattedStateSet('actor_type', 'Système', $systemEvent)
            ->assertTableColumnStateSet('actor', 'Système', $systemEvent)
            ->assertTableColumnStateSet('subject_type', null, $systemEvent)
            ->assertTableColumnStateSet('subject_id', null, $systemEvent)
            ->assertTableColumnStateSet('outcome', 'failure', $systemEvent)
            ->assertTableColumnFormattedStateSet('outcome', 'Échec', $systemEvent)
            ->assertTableColumnStateSet('failure_reason', 'operation_failed', $systemEvent)
            ->assertTableColumnFormattedStateSet('failure_reason', 'Opération échouée', $systemEvent)
            ->assertTableColumnStateSet('actor_type', 'anonymous', $anonymousEvent)
            ->assertTableColumnFormattedStateSet('actor_type', 'Anonyme', $anonymousEvent)
            ->assertTableColumnStateSet('actor', 'Anonyme', $anonymousEvent)
            ->assertTableColumnStateSet('actor', 'Utilisateur #999999 (introuvable)', $deletedActorEvent);

        $this->get(route('filament.admin.resources.audit-events.view', ['record' => $systemEvent->getKey()]))
            ->assertOk()
            ->assertSee('Système')
            ->assertSee('Opération échouée')
            ->assertSee('Non renseigné');

        $this->get(route('filament.admin.resources.audit-events.view', ['record' => $deletedActorEvent->getKey()]))
            ->assertOk()
            ->assertSee('Utilisateur #999999 (introuvable)')
            ->assertSee('Non renseigné');
    }

    public function test_access_is_strictly_limited_to_technical_admin(): void
    {
        $event = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::System,
        );
        $technicalAdmin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $management = $this->makeUserWithRole(SystemRole::Management, 'manager@example.test');
        $employee = $this->makeUserWithRole(SystemRole::Employee, 'employee@example.test');
        $withoutProfile = User::factory()->create(['email' => 'without-role@example.test']);

        $this->get(route('filament.admin.resources.audit-events.index'))
            ->assertRedirect(route('filament.admin.auth.login'));
        $this->get(route('filament.admin.resources.audit-events.view', ['record' => $event->getKey()]))
            ->assertRedirect(route('filament.admin.auth.login'));
        Livewire::test(ListAuditActivities::class)->assertForbidden();
        Livewire::test(ViewAuditActivity::class, ['record' => $event->getKey()])->assertForbidden();

        foreach ([$management, $employee, $withoutProfile] as $user) {
            $this->actingAs($user);
            $this->get(route('filament.admin.resources.audit-events.index'))->assertForbidden();
            $this->get(route('filament.admin.resources.audit-events.view', ['record' => $event->getKey()]))
                ->assertForbidden();
            Livewire::test(ListAuditActivities::class)->assertForbidden();
            Livewire::test(ViewAuditActivity::class, ['record' => $event->getKey()])->assertForbidden();
        }

        $this->actingAs($management);
        $this->assertFalse(Gate::forUser($management)->allows('viewAny', AuditActivity::class));
        $this->assertFalse(Gate::forUser($management)->allows('view', $event));

        $this->actingAs($employee);
        $this->assertFalse(Gate::forUser($employee)->allows('viewAny', AuditActivity::class));
        $this->assertFalse(Gate::forUser($employee)->allows('view', $event));

        $this->actingAs($technicalAdmin);
        $this->assertTrue(Gate::forUser($technicalAdmin)->allows('viewAny', AuditActivity::class));
        $this->assertTrue(Gate::forUser($technicalAdmin)->allows('view', $event));
        $this->assertFalse(Gate::forUser($technicalAdmin)->allows('create', AuditActivity::class));
        $this->assertFalse(Gate::forUser($technicalAdmin)->allows('update', $event));
        $this->assertFalse(Gate::forUser($technicalAdmin)->allows('delete', $event));
        $this->assertFalse(Gate::forUser($technicalAdmin)->allows('deleteAny', AuditActivity::class));
    }

    public function test_filters_work_individually_and_combined_in_database(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $actorOne = User::factory()->create(['name' => 'Acteur Un']);
        $actorTwo = User::factory()->create(['name' => 'Acteur Deux']);

        $day1 = CarbonImmutable::now()->subDays(4)->setTime(10, 0, 0);
        $day2 = CarbonImmutable::now()->subDays(3)->setTime(10, 0, 0);
        $day3 = CarbonImmutable::now()->subDays(2)->setTime(10, 0, 0);
        $day4 = CarbonImmutable::now()->subDays(1)->setTime(10, 0, 0);

        $correlationOne = (string) Str::uuid();
        $correlationTwo = (string) Str::uuid();
        $correlationThree = (string) Str::uuid();
        $correlationFour = (string) Str::uuid();

        $eventA = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::User,
            actorId: (int) $actorOne->getKey(),
            occurredAt: $day4,
            correlationId: $correlationOne,
        );
        $eventB = $this->recordEvent(
            action: 'user.updated',
            actorType: AuditActorType::User,
            actorId: (int) $actorTwo->getKey(),
            outcome: AuditOutcome::Failure,
            failureReason: AuditFailureReason::OperationFailed,
            occurredAt: $day3,
            correlationId: $correlationTwo,
        );
        $eventC = $this->recordEvent(
            action: 'employee.created',
            actorType: AuditActorType::System,
            occurredAt: $day2,
            correlationId: $correlationThree,
        );
        $eventD = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::Anonymous,
            outcome: AuditOutcome::Failure,
            failureReason: AuditFailureReason::AuthorizationDenied,
            occurredAt: $day1,
            correlationId: $correlationFour,
        );

        $this->actingAs($admin);

        Livewire::test(ListAuditActivities::class)
            ->assertCanSeeTableRecords([$eventA, $eventB, $eventC, $eventD], true)
            ->filterTable('action', 'user.created')
            ->assertCanSeeTableRecords([$eventA, $eventD])
            ->assertCanNotSeeTableRecords([$eventB, $eventC])
            ->resetTableFilters()
            ->filterTable('actor_type', 'user')
            ->assertCanSeeTableRecords([$eventA, $eventB])
            ->assertCanNotSeeTableRecords([$eventC, $eventD])
            ->resetTableFilters()
            ->filterTable('actor', (string) $actorOne->getKey())
            ->assertCanSeeTableRecords([$eventA])
            ->assertCanNotSeeTableRecords([$eventB, $eventC, $eventD])
            ->resetTableFilters()
            ->filterTable('period', [
                'from' => $day3->toDateString(),
                'to' => $day4->toDateString(),
            ])
            ->assertCanSeeTableRecords([$eventA, $eventB])
            ->assertCanNotSeeTableRecords([$eventC, $eventD])
            ->resetTableFilters()
            ->filterTable('outcome', 'failure')
            ->assertCanSeeTableRecords([$eventB, $eventD])
            ->assertCanNotSeeTableRecords([$eventA, $eventC])
            ->resetTableFilters()
            ->filterTable('correlation_id', ['value' => $correlationThree])
            ->assertCanSeeTableRecords([$eventC])
            ->assertCanNotSeeTableRecords([$eventA, $eventB, $eventD])
            ->resetTableFilters()
            ->filterTable('action', 'user.created')
            ->filterTable('outcome', 'failure')
            ->assertCanSeeTableRecords([$eventD])
            ->assertCanNotSeeTableRecords([$eventA, $eventB, $eventC]);
    }

    public function test_actor_filter_matches_causer_type_and_handles_deleted_users(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $actor = User::factory()->create(['name' => 'Acteur Filtre']);
        $actorId = (int) $actor->getKey();

        $realEvent = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::User,
            actorId: $actorId,
        );

        $otherTypeEvent = $this->insertRawAuditRow(
            action: 'user.updated',
            causerType: 'App\\Domains\\Employees\\Models\\Employee',
            causerId: $actorId,
            properties: [
                'actor_type' => AuditActorType::User->value,
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $otherTypeEventWithSystemCategory = $this->insertRawAuditRow(
            action: 'system.updated',
            causerType: 'App\\Domains\\Employees\\Models\\Employee',
            causerId: $actorId,
            properties: [
                'actor_type' => AuditActorType::System->value,
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $deletedActor = User::factory()->create(['name' => 'Acteur Supprimé']);
        $deletedActorId = (int) $deletedActor->getKey();
        $deletedActorEvent = $this->recordEvent(
            action: 'user.deleted',
            actorType: AuditActorType::User,
            actorId: $deletedActorId,
        );
        $deletedActor->delete();

        $this->assertSame((new User)->getMorphClass(), $realEvent->causer_type);
        $this->assertNotSame($realEvent->causer_type, $otherTypeEvent->causer_type);
        $this->assertSame($actorId, (int) $otherTypeEvent->causer_id);

        $this->actingAs($admin);

        Livewire::test(ListAuditActivities::class)
            ->assertCanSeeTableRecords([$realEvent, $otherTypeEvent, $otherTypeEventWithSystemCategory, $deletedActorEvent])
            ->assertTableColumnStateSet(
                'actor',
                "Utilisateur #{$actorId} (type incohérent)",
                $otherTypeEvent,
            )
            ->assertTableColumnStateSet('actor_type', 'system', $otherTypeEventWithSystemCategory)
            ->assertTableColumnStateSet('actor', 'Système', $otherTypeEventWithSystemCategory)
            ->filterTable('actor', (string) $actorId)
            ->assertCanSeeTableRecords([$realEvent])
            ->assertCanNotSeeTableRecords([$otherTypeEvent, $otherTypeEventWithSystemCategory, $deletedActorEvent])
            ->resetTableFilters()
            ->filterTable('actor', (string) $deletedActorId)
            ->assertCanSeeTableRecords([$deletedActorEvent])
            ->assertCanNotSeeTableRecords([$realEvent, $otherTypeEvent, $otherTypeEventWithSystemCategory])
            ->assertTableColumnStateSet(
                'actor',
                "Utilisateur #{$deletedActorId} (introuvable)",
                $deletedActorEvent,
            );
    }

    public function test_inconsistent_historical_actor_fields_are_handled_safely(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $user = User::factory()->create(['name' => 'Utilisateur Cible']);
        $userId = (int) $user->getKey();
        $canonicalCauserType = (new User)->getMorphClass();

        $validUserEvent = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::User,
            actorId: $userId,
        );

        $systemWithCauser = $this->insertRawAuditRow(
            action: 'system.with_causer',
            causerType: $canonicalCauserType,
            causerId: $userId,
            properties: [
                'actor_type' => AuditActorType::System->value,
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $anonymousWithCauser = $this->insertRawAuditRow(
            action: 'anonymous.with_causer',
            causerType: $canonicalCauserType,
            causerId: $userId,
            properties: [
                'actor_type' => AuditActorType::Anonymous->value,
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $userWithUnknownMorphType = $this->insertRawAuditRow(
            action: 'user.unknown_morph_type',
            causerType: 'unknown_historical_morph_type',
            causerId: $userId,
            properties: [
                'actor_type' => AuditActorType::User->value,
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $userWithoutCauserId = $this->insertRawAuditRow(
            action: 'user.missing_causer',
            causerType: $canonicalCauserType,
            causerId: null,
            properties: [
                'actor_type' => AuditActorType::User->value,
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $unknownActorTypeWithCauser = $this->insertRawAuditRow(
            action: 'unknown.actor_type',
            causerType: $canonicalCauserType,
            causerId: $userId,
            properties: [
                'actor_type' => 'unknown_type',
                'outcome' => AuditOutcome::Success->value,
                'failure_reason' => null,
                'ip_address' => null,
            ],
        );

        $this->actingAs($admin);

        Livewire::test(ListAuditActivities::class)
            ->assertOk()
            ->assertCanSeeTableRecords([
                $validUserEvent,
                $systemWithCauser,
                $anonymousWithCauser,
                $userWithUnknownMorphType,
                $userWithoutCauserId,
                $unknownActorTypeWithCauser,
            ])
            ->assertTableColumnStateSet('actor_type', 'user', $validUserEvent)
            ->assertTableColumnStateSet('actor', "Utilisateur Cible (#{$userId})", $validUserEvent)
            ->assertTableColumnStateSet('actor_type', 'system', $systemWithCauser)
            ->assertTableColumnStateSet('actor', 'Système', $systemWithCauser)
            ->assertTableColumnStateSet('actor_type', 'anonymous', $anonymousWithCauser)
            ->assertTableColumnStateSet('actor', 'Anonyme', $anonymousWithCauser)
            ->assertTableColumnStateSet('actor_type', 'user', $userWithUnknownMorphType)
            ->assertTableColumnStateSet(
                'actor',
                "Utilisateur #{$userId} (type incohérent)",
                $userWithUnknownMorphType,
            )
            ->assertTableColumnStateSet('actor_type', 'user', $userWithoutCauserId)
            ->assertTableColumnStateSet('actor', 'Utilisateur (identité incomplète)', $userWithoutCauserId)
            ->assertTableColumnFormattedStateSet('actor_type', 'Non renseigné', $unknownActorTypeWithCauser)
            ->assertTableColumnStateSet('actor', 'Non renseigné', $unknownActorTypeWithCauser)
            ->filterTable('actor', (string) $userId)
            ->assertCanSeeTableRecords([$validUserEvent])
            ->assertCanNotSeeTableRecords([
                $systemWithCauser,
                $anonymousWithCauser,
                $userWithUnknownMorphType,
                $userWithoutCauserId,
                $unknownActorTypeWithCauser,
            ]);

        $this->get(route('filament.admin.resources.audit-events.view', ['record' => $systemWithCauser->getKey()]))
            ->assertOk()
            ->assertSee('Système')
            ->assertDontSee('Utilisateur Cible');

        $this->get(route('filament.admin.resources.audit-events.view', ['record' => $anonymousWithCauser->getKey()]))
            ->assertOk()
            ->assertSee('Anonyme')
            ->assertDontSee('Utilisateur Cible');
    }

    public function test_actor_filter_uses_the_canonical_morph_class_when_a_morph_map_is_configured(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $actor = User::factory()->create(['name' => 'Acteur Morph Map']);
        $actorId = (int) $actor->getKey();

        $previousMorphMap = Relation::morphMap();

        try {
            Relation::morphMap(['user_actor' => User::class]);

            $this->assertSame('user_actor', (new User)->getMorphClass());

            $mappedEvent = $this->recordEvent(
                action: 'user.created',
                actorType: AuditActorType::User,
                actorId: $actorId,
            );

            $otherTypeEvent = $this->insertRawAuditRow(
                action: 'user.updated',
                causerType: User::class,
                causerId: $actorId,
                properties: [
                    'actor_type' => AuditActorType::User->value,
                    'outcome' => AuditOutcome::Success->value,
                    'failure_reason' => null,
                    'ip_address' => null,
                ],
            );

            $this->assertSame('user_actor', $mappedEvent->causer_type);
            $this->assertSame(User::class, $otherTypeEvent->causer_type);

            $this->actingAs($admin);

            Livewire::test(ListAuditActivities::class)
                ->assertCanSeeTableRecords([$mappedEvent, $otherTypeEvent])
                ->filterTable('actor', (string) $actorId)
                ->assertCanSeeTableRecords([$mappedEvent])
                ->assertCanNotSeeTableRecords([$otherTypeEvent]);
        } finally {
            Relation::morphMap($previousMorphMap, false);
        }
    }

    public function test_forbidden_metadata_is_never_rendered_in_list_or_detail(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');

        $allowedValues = [
            'source' => 'SOURCE_AUTORISEE_4172',
            'operation' => 'OPERATION_AUTORISEE_8356',
            'document_type' => 'DOCUMENT_AUTORISE_2948',
        ];
        $forbiddenValues = [
            'salary' => 'SALARY_SECRET_9481',
            'bank_account' => 'BANK_ACCOUNT_SECRET_7731',
            'document_content' => 'DOCUMENT_CONTENT_SECRET_5529',
        ];

        $event = $this->insertAuditRowWithRawMetadata(array_merge(
            [
                'actor_type' => 'system',
                'outcome' => 'success',
                'failure_reason' => null,
                'ip_address' => null,
            ],
            $allowedValues,
            $forbiddenValues,
        ));

        $this->actingAs($admin);

        $listResponse = $this->get(route('filament.admin.resources.audit-events.index'))
            ->assertOk()
            ->assertSee('metadata.confidentiality');

        $detailResponse = $this->get(route('filament.admin.resources.audit-events.view', ['record' => $event->getKey()]))
            ->assertOk()
            ->assertSee('metadata.confidentiality');

        foreach ($allowedValues as $key => $value) {
            $detailResponse
                ->assertSee("{$key} : {$value}")
                ->assertSee($value);
        }

        foreach ($forbiddenValues as $key => $value) {
            $this->assertStringNotContainsString($key, $listResponse->getContent());
            $this->assertStringNotContainsString($value, $listResponse->getContent());
            $this->assertStringNotContainsString($key, $detailResponse->getContent());
            $this->assertStringNotContainsString($value, $detailResponse->getContent());
        }

        $this->assertStringNotContainsString('ATTRIBUTE_CHANGES_SECRET_6604', $listResponse->getContent());
        $this->assertStringNotContainsString('ATTRIBUTE_CHANGES_SECRET_6604', $detailResponse->getContent());
        $this->assertStringNotContainsString('attribute_changes', $detailResponse->getContent());

        $listComponent = Livewire::test(ListAuditActivities::class)->assertOk();
        $detailComponent = Livewire::test(ViewAuditActivity::class, ['record' => $event->getKey()])->assertOk();

        foreach ($allowedValues as $key => $value) {
            $detailComponent->assertSee("{$key} : {$value}");
        }

        foreach ($forbiddenValues as $key => $value) {
            $this->assertStringNotContainsString($key, $listComponent->html());
            $this->assertStringNotContainsString($value, $listComponent->html());
            $this->assertStringNotContainsString($key, $detailComponent->html());
            $this->assertStringNotContainsString($value, $detailComponent->html());
        }
    }

    public function test_audit_resource_is_read_only_on_server_and_in_filament(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $event = $this->recordEvent(
            action: 'user.created',
            actorType: AuditActorType::System,
            properties: ['source' => 'api'],
        );

        $this->actingAs($admin);

        $this->assertTrue(AuditActivityResource::canViewAny());
        $this->assertFalse(AuditActivityResource::canCreate());
        $this->assertFalse(AuditActivityResource::canEdit($event));
        $this->assertFalse(AuditActivityResource::canDelete($event));
        $this->assertFalse(AuditActivityResource::canDeleteAny());
        $this->assertFalse(AuditActivityResource::canRestore($event));
        $this->assertFalse(AuditActivityResource::canRestoreAny());
        $this->assertFalse(AuditActivityResource::canForceDelete($event));
        $this->assertFalse(AuditActivityResource::canForceDeleteAny());
        $this->assertFalse(AuditActivityResource::canReorder());
        $this->assertFalse(AuditActivityResource::canReplicate($event));

        $this->assertFalse(Route::has('filament.admin.resources.audit-events.create'));
        $this->assertFalse(Route::has('filament.admin.resources.audit-events.edit'));

        $auditRouteNames = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route): ?string => $route->getName())
            ->filter(fn (?string $name): bool => is_string($name) && str_starts_with($name, 'filament.admin.resources.audit-events.'))
            ->sort()
            ->values()
            ->all();

        $this->assertSame([
            'filament.admin.resources.audit-events.index',
            'filament.admin.resources.audit-events.view',
        ], $auditRouteNames);

        Livewire::test(ListAuditActivities::class)
            ->assertActionDoesNotExist('create')
            ->assertTableActionDoesNotExist('edit', null, $event)
            ->assertTableActionDoesNotExist('delete', null, $event)
            ->assertTableActionDoesNotExist('restore', null, $event)
            ->assertTableActionDoesNotExist('force-delete', null, $event)
            ->assertTableActionDoesNotExist('replicate', null, $event)
            ->assertTableBulkActionDoesNotExist('delete')
            ->assertTableBulkActionDoesNotExist('force-delete')
            ->assertTableBulkActionDoesNotExist('restore');

        Livewire::test(ViewAuditActivity::class, ['record' => $event->getKey()])
            ->assertActionDoesNotExist('edit')
            ->assertActionDoesNotExist('delete')
            ->assertActionDoesNotExist('restore')
            ->assertActionDoesNotExist('force-delete')
            ->assertActionDoesNotExist('replicate');

        $abilities = [
            'create' => AuditActivity::class,
            'update' => $event,
            'delete' => $event,
            'deleteAny' => AuditActivity::class,
            'restore' => $event,
            'restoreAny' => AuditActivity::class,
            'forceDelete' => $event,
            'forceDeleteAny' => AuditActivity::class,
            'replicate' => $event,
            'reorder' => AuditActivity::class,
        ];

        foreach ($abilities as $ability => $record) {
            $this->assertFalse(
                Gate::forUser($admin)->allows($ability, $record),
                "L'ability {$ability} doit être refusée pour le journal Audit.",
            );
        }

        $event->refresh();
        $originalDescription = $event->description;
        $originalProperties = $event->properties?->all();

        try {
            $event->description = 'user.tampered';
            $event->save();
            $this->fail('La ressource Audit ne doit jamais permettre de modifier un événement.');
        } catch (LogicException) {
            // Protection du modèle Audit attendue.
        }

        try {
            AuditActivity::query()->whereKey($event->getKey())->delete();
            $this->fail('La ressource Audit ne doit jamais permettre de supprimer un événement.');
        } catch (LogicException) {
            // Protection du modèle Audit attendue.
        }

        try {
            DB::table('activity_log')->where('id', $event->getKey())->update(['description' => 'user.tampered']);
            $this->fail('La ressource Audit ne doit jamais permettre de modifier les métadonnées.');
        } catch (LogicException) {
            // Protection du query builder Audit attendue.
        }

        $event->refresh();

        $this->assertSame($originalDescription, $event->description);
        $this->assertSame($originalProperties, $event->properties?->all());
        $this->assertDatabaseCount('activity_log', 1);

        $this->expectException(AuthorizationException::class);
        Gate::forUser($admin)->authorize('update', $event);
    }

    public function test_list_is_paginated_and_default_sorted_most_recent_first(): void
    {
        $admin = $this->makeUserWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $baseTime = CarbonImmutable::now()->subHour();

        $events = [];

        for ($index = 0; $index < 30; $index++) {
            $events[] = $this->recordEvent(
                action: 'user.created',
                actorType: AuditActorType::System,
                occurredAt: $baseTime->addMinutes($index),
            );
        }

        $newestFirst = array_reverse($events);

        $this->actingAs($admin);

        $component = Livewire::test(ListAuditActivities::class)
            ->assertOk()
            ->assertCountTableRecords(30)
            ->assertCanSeeTableRecords(array_slice($newestFirst, 0, 25), true)
            ->assertCanNotSeeTableRecords(array_slice($newestFirst, 25));

        $this->assertSame(25, $component->instance()->getTableRecordsPerPage());
    }

    private function makeUserWithRole(SystemRole $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }

    /**
     * Insère une ligne de fixture dans la base SQLite de test uniquement.
     *
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>|null  $attributeChanges
     */
    private function insertRawAuditRow(
        string $action,
        ?string $causerType = null,
        ?int $causerId = null,
        array $properties = [],
        ?array $attributeChanges = null,
    ): AuditActivity {
        $eventUuid = (string) Str::uuid();
        $correlationId = (string) Str::uuid();
        $timestamp = CarbonImmutable::now()->subMinute()->format('Y-m-d H:i:s');

        DB::connection()->insert(
            'insert into activity_log (event_uuid, log_name, description, event, causer_type, causer_id, correlation_id, attribute_changes, properties, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $eventUuid,
                'audit',
                $action,
                null,
                $causerType,
                $causerId,
                $correlationId,
                $attributeChanges === null ? null : json_encode($attributeChanges, JSON_THROW_ON_ERROR),
                json_encode($properties, JSON_THROW_ON_ERROR),
                $timestamp,
                $timestamp,
            ],
        );

        return AuditActivity::query()->where('event_uuid', $eventUuid)->firstOrFail();
    }

    /**
     * Insère une ligne historique/corrompue directement en base de test afin
     * de vérifier que l'interface ne rend jamais de métadonnées interdites,
     * même lorsqu'elles préexistent dans le stockage.
     *
     * @param  array<string, mixed>  $properties
     */
    private function insertAuditRowWithRawMetadata(array $properties): AuditActivity
    {
        return $this->insertRawAuditRow(
            action: 'metadata.confidentiality',
            properties: $properties,
            attributeChanges: ['secret_attribute_changes' => 'ATTRIBUTE_CHANGES_SECRET_6604'],
        );
    }

    /**
     * @param  array<string, scalar|null>  $properties
     */
    private function recordEvent(
        string $action,
        AuditActorType $actorType,
        ?int $actorId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        AuditOutcome $outcome = AuditOutcome::Success,
        ?AuditFailureReason $failureReason = null,
        ?string $ipAddress = null,
        ?string $correlationId = null,
        ?CarbonImmutable $occurredAt = null,
        array $properties = [],
    ): AuditActivity {
        $event = new AuditEventData(
            action: $action,
            actorType: $actorType,
            actorId: $actorId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            outcome: $outcome,
            failureReason: $failureReason,
            ipAddress: $ipAddress,
            correlationId: $correlationId,
            occurredAt: $occurredAt,
            properties: $properties,
        );

        $this->app->make(AuditLogger::class)->record($event);

        return AuditActivity::query()->where('event_uuid', $event->eventUuid)->firstOrFail();
    }
}
