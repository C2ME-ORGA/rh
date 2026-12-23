<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditFindCommandTest extends TestCase
{
    use RefreshDatabase;

    private function record(
        string $action,
        ?AuditActorType $actorType = null,
        ?int $actorId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        AuditOutcome $outcome = AuditOutcome::Success,
        ?AuditFailureReason $failureReason = null,
        ?CarbonImmutable $occurredAt = null,
        ?string $correlationId = null,
        array $properties = [],
    ): AuditEventData {
        $event = new AuditEventData(
            action: $action,
            actorType: $actorType ?? AuditActorType::System,
            actorId: $actorId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            outcome: $outcome,
            failureReason: $failureReason,
            correlationId: $correlationId,
            occurredAt: $occurredAt,
            properties: $properties,
        );

        $this->app->make(AuditLogger::class)->record($event);

        return $event;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    private function find(array $options = []): array
    {
        $exitCode = Artisan::call('audit:find', $options);

        return [$exitCode, Artisan::output()];
    }

    public function test_finds_events_by_event_uuid_and_correlation_id(): void
    {
        $actor = User::factory()->create();
        $correlationId = (string) Str::uuid();

        $first = $this->record(
            'test.first',
            actorType: AuditActorType::User,
            actorId: (int) $actor->getKey(),
            subjectType: User::class,
            subjectId: (int) $actor->getKey(),
            correlationId: $correlationId,
            occurredAt: CarbonImmutable::now()->subMinutes(10),
        );
        $this->record('test.second', occurredAt: CarbonImmutable::now()->subMinutes(5));

        [$exitCode, $output] = $this->find(['--event-uuid' => $first->eventUuid]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.first', $output);
        $this->assertStringNotContainsString('test.second', $output);
        $this->assertStringContainsString($first->eventUuid, $output);

        [$exitCode, $output] = $this->find(['--correlation-id' => $correlationId]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.first', $output);
        $this->assertStringNotContainsString('test.second', $output);
        $this->assertStringContainsString($correlationId, $output);
    }

    public function test_finds_events_by_actor_resource_action_and_outcome(): void
    {
        $actor = User::factory()->create();

        $this->record(
            'test.actor',
            actorType: AuditActorType::User,
            actorId: (int) $actor->getKey(),
            subjectType: User::class,
            subjectId: (int) $actor->getKey(),
            occurredAt: CarbonImmutable::now()->subMinutes(10),
        );
        $this->record('test.system', occurredAt: CarbonImmutable::now()->subMinutes(5));
        $this->record(
            'test.failure',
            outcome: AuditOutcome::Failure,
            failureReason: AuditFailureReason::OperationFailed,
            occurredAt: CarbonImmutable::now()->subMinute(),
        );

        [$exitCode, $output] = $this->find(['--actor' => (string) $actor->getKey()]);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.actor', $output);
        $this->assertStringNotContainsString('test.system', $output);
        $this->assertStringNotContainsString('test.failure', $output);

        [$exitCode, $output] = $this->find(['--actor-type' => 'system']);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.system', $output);
        $this->assertStringNotContainsString('test.actor', $output);

        [$exitCode, $output] = $this->find(['--action' => 'test.actor']);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.actor', $output);
        $this->assertStringNotContainsString('test.system', $output);

        [$exitCode, $output] = $this->find([
            '--resource-type' => User::class,
            '--resource-id' => (string) $actor->getKey(),
        ]);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.actor', $output);
        $this->assertStringNotContainsString('test.system', $output);

        [$exitCode, $output] = $this->find(['--outcome' => 'failure']);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.failure', $output);
        $this->assertStringContainsString('operation_failed', $output);
        $this->assertStringNotContainsString('test.system', $output);
    }

    public function test_filters_by_period_with_inclusive_day_boundaries(): void
    {
        $this->record('test.old', occurredAt: CarbonImmutable::now()->subDays(3));
        $this->record('test.today', occurredAt: CarbonImmutable::now()->subMinutes(2));

        [$exitCode, $output] = $this->find([
            '--from' => CarbonImmutable::now()->subDay()->toDateString(),
            '--to' => CarbonImmutable::today()->toDateString(),
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.today', $output);
        $this->assertStringNotContainsString('test.old', $output);
    }

    public function test_limits_and_orders_results_chronologically_descending(): void
    {
        $this->record('test.first', occurredAt: CarbonImmutable::now()->subMinutes(10));
        $this->record('test.second', occurredAt: CarbonImmutable::now()->subMinutes(5));
        $this->record('test.third', occurredAt: CarbonImmutable::now()->subMinute());

        [$exitCode, $output] = $this->find(['--limit' => '2', '--page' => '1']);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Total : 3', $output);
        $this->assertStringContainsString('test.third', $output);
        $this->assertStringContainsString('test.second', $output);
        $this->assertStringNotContainsString('test.first', $output);
        $this->assertLessThan(strpos($output, 'test.second'), strpos($output, 'test.third'));

        [$exitCode, $output] = $this->find(['--limit' => '2', '--page' => '2']);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.first', $output);
        $this->assertStringNotContainsString('test.second', $output);
        $this->assertStringNotContainsString('test.third', $output);
    }

    public function test_sensitive_metadata_is_never_printed_and_events_are_not_modified(): void
    {
        $event = $this->record(
            'test.metadata',
            properties: [
                'source' => 'canary-source-value',
                'operation' => 'canary-operation-value',
                'document_type' => 'canary-document-value',
            ],
            occurredAt: CarbonImmutable::now()->subMinute(),
        );

        $before = DB::table('activity_log')->where('event_uuid', $event->eventUuid)->first();

        DB::flushQueryLog();
        DB::enableQueryLog();

        [$exitCode, $output] = $this->find(['--event-uuid' => $event->eventUuid]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test.metadata', $output);
        $this->assertStringNotContainsString('canary-source-value', $output);
        $this->assertStringNotContainsString('canary-operation-value', $output);
        $this->assertStringNotContainsString('canary-document-value', $output);
        $this->assertEquals($before, DB::table('activity_log')->where('event_uuid', $event->eventUuid)->first());

        foreach ($queries as $query) {
            $sql = ltrim((string) ($query['query'] ?? ''));

            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|alter|drop|create)\b/i', $sql);
        }
    }

    public function test_invalid_options_are_rejected(): void
    {
        $cases = [
            [['--event-uuid' => 'not-a-uuid'], 'UUID'],
            [['--correlation-id' => 'not-a-uuid'], 'UUID'],
            [['--action' => 'invalid action'], 'Action'],
            [['--outcome' => 'unknown'], 'Résultat'],
            [['--actor-type' => 'root'], 'Type d’acteur'],
            [['--actor' => '-1'], 'Acteur'],
            [['--actor-type' => 'system', '--actor-id' => '5'], 'identifiant d’acteur'],
            [['--resource-type' => 'bad type'], 'Type de ressource'],
            [['--from' => 'not-a-date'], 'Date'],
            [['--from' => '2026-12-20', '--to' => '2026-12-19'], 'date de début'],
            [['--limit' => '0'], '--limit'],
            [['--limit' => '101'], '--limit'],
            [['--page' => '0'], '--page'],
            [['--outcome' => 'success', '--result' => 'failure'], 'contradictoires'],
            [['--resource-type' => User::class, '--subject-type' => 'Other'], 'contradictoires'],
            [['--id' => 'abc'], '--id'],
        ];

        foreach ($cases as [$options, $expectedMessage]) {
            $exitCode = Artisan::call('audit:find', $options);
            $output = Artisan::output();

            $this->assertSame(2, $exitCode, 'Options invalides acceptées : '.json_encode($options));
            $this->assertStringContainsString($expectedMessage, $output);
        }
    }

    public function test_fails_cleanly_when_database_is_unavailable(): void
    {
        $previousDefault = config('database.default');
        config()->set('database.default', 'missing_audit_database');

        try {
            $exitCode = Artisan::call('audit:find');
            $output = Artisan::output();
        } finally {
            config()->set('database.default', $previousDefault);
        }

        $this->assertSame(2, $exitCode);
        $this->assertStringContainsString('Recherche Audit impossible', $output);
    }
}
