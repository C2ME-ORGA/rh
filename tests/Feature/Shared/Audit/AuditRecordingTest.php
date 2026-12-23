<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Http\Middleware\AssignAuditCorrelationId;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Support\AuditContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AuditRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function logger(): AuditLogger
    {
        return $this->app->make(AuditLogger::class);
    }

    public function test_successful_event_is_persisted_with_normalized_fields(): void
    {
        $eventUuid = (string) Str::uuid();
        $correlationId = (string) Str::uuid();
        $occurredAt = CarbonImmutable::parse('2026-12-23 10:15:30');

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::User,
            actorId: 42,
            subjectType: 'App\\Domains\\Employees\\Models\\Employee',
            subjectId: 7,
            outcome: AuditOutcome::Success,
            ipAddress: '192.0.2.10',
            correlationId: $correlationId,
            eventUuid: $eventUuid,
            occurredAt: $occurredAt,
            properties: [
                'source' => 'api',
                'operation' => 'create',
                'document_type' => 'employee',
            ],
        ));

        $row = DB::table('activity_log')->first();

        $this->assertNotNull($row);
        $this->assertSame($eventUuid, $row->event_uuid);
        $this->assertSame($correlationId, $row->correlation_id);
        $this->assertSame('audit', $row->log_name);
        $this->assertSame('user.created', $row->description);
        $this->assertSame('App\\Models\\User', $row->causer_type);
        $this->assertSame(42, (int) $row->causer_id);
        $this->assertSame('App\\Domains\\Employees\\Models\\Employee', $row->subject_type);
        $this->assertSame(7, (int) $row->subject_id);
        $this->assertNull($row->event);
        $this->assertNull($row->attribute_changes);
        $this->assertSame(
            $occurredAt->format('Y-m-d H:i:s'),
            Carbon::parse($row->created_at)->format('Y-m-d H:i:s'),
        );

        $properties = json_decode((string) $row->properties, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([
            'actor_type' => 'user',
            'outcome' => 'success',
            'failure_reason' => null,
            'ip_address' => '192.0.2.10',
            'source' => 'api',
            'operation' => 'create',
            'document_type' => 'employee',
        ], $properties);
    }

    public function test_failed_event_is_persisted_without_user_causer(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'authorization.role_assigned',
            actorType: AuditActorType::System,
            subjectType: 'user',
            subjectId: 15,
            outcome: AuditOutcome::Failure,
            failureReason: AuditFailureReason::AuthorizationDenied,
        ));

        $row = DB::table('activity_log')->first();

        $this->assertNotNull($row);
        $this->assertSame('authorization.role_assigned', $row->description);
        $this->assertNull($row->causer_type);
        $this->assertNull($row->causer_id);
        $this->assertSame('user', $row->subject_type);
        $this->assertSame(15, (int) $row->subject_id);

        $properties = json_decode((string) $row->properties, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('system', $properties['actor_type']);
        $this->assertSame('failure', $properties['outcome']);
        $this->assertSame('authorization_denied', $properties['failure_reason']);
    }

    public function test_all_actor_types_are_persisted_with_expected_causer_shape(): void
    {
        $actors = [
            'user' => [AuditActorType::User, 9, (new User)->getMorphClass(), 9],
            'system' => [AuditActorType::System, null, null, null],
            'anonymous' => [AuditActorType::Anonymous, null, null, null],
        ];

        foreach ($actors as $expectedType => [$actorType, $actorId]) {
            $this->logger()->record(new AuditEventData(
                action: 'authentication.login_succeeded',
                actorType: $actorType,
                actorId: $actorId,
            ));
        }

        $rows = DB::table('activity_log')->orderBy('id')->get();

        $this->assertCount(3, $rows);

        foreach ($actors as $expectedType => [$actorType, $actorId, $expectedCauserType, $expectedCauserId]) {
            $row = $rows->shift();
            $properties = json_decode((string) $row->properties, true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame($expectedType, $properties['actor_type']);
            $this->assertSame($expectedCauserType, $row->causer_type);
            $this->assertSame($expectedCauserId, $row->causer_id === null ? null : (int) $row->causer_id);
        }
    }

    public function test_all_failure_reasons_are_persisted(): void
    {
        foreach (AuditFailureReason::cases() as $reason) {
            $this->logger()->record(new AuditEventData(
                action: 'sensitive_data.accessed',
                actorType: AuditActorType::System,
                outcome: AuditOutcome::Failure,
                failureReason: $reason,
            ));
        }

        $rows = DB::table('activity_log')->orderBy('id')->get();

        $this->assertCount(count(AuditFailureReason::cases()), $rows);

        foreach (AuditFailureReason::cases() as $index => $reason) {
            $properties = json_decode((string) $rows[$index]->properties, true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame('failure', $properties['outcome']);
            $this->assertSame($reason->value, $properties['failure_reason']);
        }
    }

    public function test_event_uuid_is_unique_per_recorded_event(): void
    {
        $first = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        );
        $second = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        );

        $this->logger()->record($first);
        $this->logger()->record($second);

        $storedUuids = DB::table('activity_log')->pluck('event_uuid')->all();

        $this->assertCount(2, array_unique($storedUuids));
        $this->assertContains($first->eventUuid, $storedUuids);
        $this->assertContains($second->eventUuid, $storedUuids);

        $this->assertTrue(Str::isUuid($storedUuids[0]));
        $this->assertTrue(Str::isUuid($storedUuids[1]));
    }

    public function test_duplicate_event_uuid_is_rejected_by_database_constraint(): void
    {
        $eventUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                eventUuid: $eventUuid,
            ));

            $this->fail('Un event_uuid dupliqué doit être refusé.');
        } catch (QueryException) {
            $this->assertDatabaseCount('activity_log', 1);
        }
    }

    public function test_explicit_correlation_id_takes_precedence_over_context(): void
    {
        $context = $this->app->make(AuditContext::class);
        $context->set((string) Str::uuid());

        $explicit = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            correlationId: $explicit,
        ));

        $this->assertDatabaseHas('activity_log', ['correlation_id' => $explicit]);
    }

    public function test_events_from_same_operation_reuse_context_correlation_id(): void
    {
        $context = $this->app->make(AuditContext::class);
        $context->clear();
        $correlationId = $context->startNew();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));
        $this->logger()->record(new AuditEventData(
            action: 'user.updated',
            actorType: AuditActorType::System,
        ));

        $stored = DB::table('activity_log')->pluck('correlation_id')->all();

        $this->assertSame([$correlationId, $correlationId], $stored);
    }

    public function test_correlation_id_is_generated_server_side_when_no_context_exists(): void
    {
        $context = $this->app->make(AuditContext::class);
        $context->clear();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $correlationId = DB::table('activity_log')->value('correlation_id');

        $this->assertIsString($correlationId);
        $this->assertTrue(Str::isUuid($correlationId));
        $this->assertSame($correlationId, $context->current());
    }

    public function test_http_middleware_generates_server_side_correlation_id_and_ignores_client_header(): void
    {
        $context = $this->app->make(AuditContext::class);
        $context->clear();

        $middleware = $this->app->make(AssignAuditCorrelationId::class);
        $clientValue = (string) Str::uuid();

        $request = Request::create('/employees', 'GET');
        $request->headers->set('X-Correlation-Id', $clientValue);

        $firstResponse = $middleware->handle($request, fn (): Response => response('ok'));
        $firstCorrelationId = $request->attributes->get(AssignAuditCorrelationId::REQUEST_ATTRIBUTE);

        $this->assertSame(200, $firstResponse->getStatusCode());
        $this->assertIsString($firstCorrelationId);
        $this->assertTrue(Str::isUuid($firstCorrelationId));
        $this->assertNotSame($clientValue, $firstCorrelationId);
        $this->assertNull($context->current());

        $secondRequest = Request::create('/employees', 'GET');
        $middleware->handle($secondRequest, fn (): Response => response('ok'));
        $secondCorrelationId = $secondRequest->attributes->get(AssignAuditCorrelationId::REQUEST_ATTRIBUTE);

        $this->assertIsString($secondCorrelationId);
        $this->assertNotSame($firstCorrelationId, $secondCorrelationId);
        $this->assertNull($context->current());
    }

    public function test_sensitive_properties_cannot_be_recorded(): void
    {
        $event = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            properties: ['source' => 'api'],
        );

        $this->logger()->record($event);

        $properties = (string) DB::table('activity_log')->value('properties');

        $this->assertStringNotContainsString('password', $properties);
        $this->assertStringNotContainsString('token', $properties);
        $this->assertStringNotContainsString('secret', $properties);
        $this->assertStringNotContainsString('old', $properties);
        $this->assertStringNotContainsString('new', $properties);
    }

    public function test_invalid_metadata_aborts_event_construction_and_persistence(): void
    {
        $invalidPayloads = [
            'clé inconnue' => ['custom_key' => 'value'],
            'clé réservée' => ['outcome' => 'success'],
            'donnée sensible en clé' => ['password' => 'secret'],
            'donnée sensible en valeur' => ['source' => 'password=secret'],
            'structure imbriquée' => ['source' => ['nested' => true]],
            'valeur non finie' => ['source' => NAN],
            'caractère de contrôle' => ['source' => "line\nbreak"],
            'utf8 invalide' => ['source' => "\xB1\x31"],
            'valeur trop longue' => ['source' => str_repeat('a', 256)],
        ];

        foreach ($invalidPayloads as $label => $properties) {
            try {
                $this->logger()->record(new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    properties: $properties,
                ));

                $this->fail("La métadonnée invalide ({$label}) doit empêcher l’écriture.");
            } catch (\InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_write_failure_propagates_and_does_not_persist_partial_record(): void
    {
        $eventUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        $exceptionRaised = false;

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.updated',
                actorType: AuditActorType::System,
                eventUuid: $eventUuid,
            ));
        } catch (QueryException) {
            $exceptionRaised = true;
        }

        $this->assertTrue($exceptionRaised, 'Les erreurs d’écriture Audit ne doivent pas être avalées.');
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_write_failure_rolls_back_business_transaction(): void
    {
        $eventUuid = (string) Str::uuid();
        $usersBefore = User::query()->count();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        $exceptionRaised = false;

        try {
            DB::transaction(function () use ($eventUuid): void {
                User::factory()->create();

                $this->logger()->record(new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    eventUuid: $eventUuid,
                ));
            });
        } catch (QueryException) {
            $exceptionRaised = true;
        }

        $this->assertTrue($exceptionRaised);
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_audit_activity_model_exposes_custom_columns_and_collection_properties(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            properties: ['source' => 'api'],
        ));

        $activity = AuditActivity::query()->firstOrFail();

        $this->assertTrue(Str::isUuid($activity->event_uuid));
        $this->assertTrue(Str::isUuid($activity->correlation_id));
        $this->assertSame('user.created', $activity->description);
        $this->assertSame('api', $activity->getProperty('source'));
        $this->assertSame('system', $activity->getProperty('actor_type'));
    }

    public function test_causer_user_relation_resolves_only_consistent_user_actors(): void
    {
        $actor = User::factory()->create(['name' => 'Acteur Valide']);
        $actorId = (int) $actor->getKey();
        $canonicalCauserType = (new User)->getMorphClass();

        $event = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::User,
            actorId: $actorId,
        );
        $this->logger()->record($event);

        $validEvent = AuditActivity::query()->where('event_uuid', $event->eventUuid)->firstOrFail();

        $this->assertTrue($validEvent->hasConsistentUserCauserIdentity());
        $this->assertInstanceOf(User::class, $validEvent->causerUser);
        $this->assertSame($actorId, (int) $validEvent->causerUser->getKey());
        $this->assertInstanceOf(User::class, $validEvent->causerUser()->first());

        $eagerValidEvent = AuditActivity::query()
            ->with('causerUser')
            ->findOrFail($validEvent->getKey());

        $this->assertTrue($eagerValidEvent->hasConsistentUserCauserIdentity());
        $this->assertInstanceOf(User::class, $eagerValidEvent->getRelation('causerUser'));
        $this->assertSame($actorId, (int) $eagerValidEvent->getRelation('causerUser')->getKey());

        $this->logger()->record(new AuditEventData(
            action: 'system.synchronized',
            actorType: AuditActorType::System,
        ));
        $this->logger()->record(new AuditEventData(
            action: 'authentication.login_failed',
            actorType: AuditActorType::Anonymous,
        ));

        $systemEvent = AuditActivity::query()
            ->where('properties->actor_type', AuditActorType::System->value)
            ->firstOrFail();
        $anonymousEvent = AuditActivity::query()
            ->where('properties->actor_type', AuditActorType::Anonymous->value)
            ->firstOrFail();

        foreach ([$systemEvent, $anonymousEvent] as $nonUserEvent) {
            $this->assertFalse($nonUserEvent->hasConsistentUserCauserIdentity());
            $this->assertNull($nonUserEvent->causerUser);
            $this->assertNull($nonUserEvent->causerUser()->first());
        }

        $inconsistentEvents = [
            $this->insertRawAuditRow(
                action: 'system.with_causer',
                causerType: $canonicalCauserType,
                causerId: $actorId,
                properties: [
                    'actor_type' => AuditActorType::System->value,
                    'outcome' => AuditOutcome::Success->value,
                    'failure_reason' => null,
                    'ip_address' => null,
                ],
            ),
            $this->insertRawAuditRow(
                action: 'anonymous.with_causer',
                causerType: $canonicalCauserType,
                causerId: $actorId,
                properties: [
                    'actor_type' => AuditActorType::Anonymous->value,
                    'outcome' => AuditOutcome::Success->value,
                    'failure_reason' => null,
                    'ip_address' => null,
                ],
            ),
            $this->insertRawAuditRow(
                action: 'user.unknown_morph_type',
                causerType: 'unknown_historical_morph_type',
                causerId: $actorId,
                properties: [
                    'actor_type' => AuditActorType::User->value,
                    'outcome' => AuditOutcome::Success->value,
                    'failure_reason' => null,
                    'ip_address' => null,
                ],
            ),
            $this->insertRawAuditRow(
                action: 'user.missing_causer_id',
                causerType: $canonicalCauserType,
                causerId: null,
                properties: [
                    'actor_type' => AuditActorType::User->value,
                    'outcome' => AuditOutcome::Success->value,
                    'failure_reason' => null,
                    'ip_address' => null,
                ],
            ),
            $this->insertRawAuditRow(
                action: 'user.missing_actor_type',
                causerType: $canonicalCauserType,
                causerId: $actorId,
                properties: [],
            ),
        ];

        foreach ($inconsistentEvents as $inconsistentEvent) {
            $this->assertFalse($inconsistentEvent->hasConsistentUserCauserIdentity());
            $this->assertNull($inconsistentEvent->causerUser);
            $this->assertNull($inconsistentEvent->causerUser()->first());

            $inconsistentEvent->setRelation('causerUser', $actor);
            $this->assertNull($inconsistentEvent->getRelation('causerUser'));
            $inconsistentEvent->setRelations(['causerUser' => $actor]);
            $this->assertNull($inconsistentEvent->getRelation('causerUser'));

            $eagerEvent = AuditActivity::query()
                ->with('causerUser')
                ->findOrFail($inconsistentEvent->getKey());

            $this->assertFalse($eagerEvent->hasConsistentUserCauserIdentity());
            $this->assertNull($eagerEvent->getRelation('causerUser'));
            $this->assertNull($eagerEvent->causerUser);
        }

        $deletedActorEventData = new AuditEventData(
            action: 'user.deleted',
            actorType: AuditActorType::User,
            actorId: $actorId,
        );
        $this->logger()->record($deletedActorEventData);
        $deletedActorEvent = AuditActivity::query()
            ->where('event_uuid', $deletedActorEventData->eventUuid)
            ->firstOrFail();

        $actor->delete();

        $this->assertTrue($deletedActorEvent->hasConsistentUserCauserIdentity());
        $this->assertNull($deletedActorEvent->causerUser);
        $this->assertNull($deletedActorEvent->causerUser()->first());
    }

    public function test_causer_user_relation_does_not_resolve_events_after_a_morph_map_change(): void
    {
        $previousMorphMap = Relation::morphMap();

        try {
            Relation::morphMap(['user_actor' => User::class]);

            $actor = User::factory()->create(['name' => 'Acteur Morph Map']);
            $actorId = (int) $actor->getKey();
            $event = new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::User,
                actorId: $actorId,
            );

            $this->logger()->record($event);

            $activity = AuditActivity::query()
                ->where('event_uuid', $event->eventUuid)
                ->firstOrFail();

            $this->assertSame('user_actor', $activity->causer_type);
            $this->assertTrue($activity->hasConsistentUserCauserIdentity());
            $this->assertInstanceOf(User::class, $activity->causerUser);
        } finally {
            Relation::morphMap($previousMorphMap, false);
        }

        $historicalActivity = AuditActivity::query()
            ->where('event_uuid', $event->eventUuid)
            ->firstOrFail();
        $eagerHistoricalActivity = AuditActivity::query()
            ->with('causerUser')
            ->findOrFail($historicalActivity->getKey());

        $this->assertSame('user_actor', $historicalActivity->causer_type);
        $this->assertFalse($historicalActivity->hasConsistentUserCauserIdentity());
        $this->assertNull($historicalActivity->causerUser);
        $this->assertNull($historicalActivity->causerUser()->first());
        $this->assertNull($eagerHistoricalActivity->getRelation('causerUser'));
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function insertRawAuditRow(
        string $action,
        ?string $causerType,
        ?int $causerId,
        array $properties,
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
                null,
                json_encode($properties, JSON_THROW_ON_ERROR),
                $timestamp,
                $timestamp,
            ],
        );

        return AuditActivity::query()->where('event_uuid', $eventUuid)->firstOrFail();
    }
}
