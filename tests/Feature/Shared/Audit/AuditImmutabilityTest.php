<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Models\AuditActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class AuditImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private function recordEvent(): AuditActivity
    {
        $this->app->make(AuditLogger::class)->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            properties: ['source' => 'api'],
        ));

        return AuditActivity::query()->firstOrFail();
    }

    /**
     * @param  callable(): mixed  $mutation
     */
    private function assertMutationRejected(callable $mutation): void
    {
        try {
            $mutation();

            $this->fail('Une mutation d’événement Audit doit être refusée.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Audit', $exception->getMessage());
        }
    }

    private function assertOriginalEventIsIntact(): void
    {
        $this->assertDatabaseCount('activity_log', 1);
        $row = DB::table('activity_log')->firstOrFail();

        $this->assertSame('user.created', $row->description);
        $this->assertSame('audit', $row->log_name);
    }

    public function test_existing_event_cannot_be_modified_through_model_save_or_update(): void
    {
        $activity = $this->recordEvent();

        $activity->description = 'user.modified';
        $this->assertMutationRejected(fn () => $activity->save());

        $fresh = AuditActivity::query()->findOrFail($activity->getKey());
        $this->assertMutationRejected(fn () => $fresh->update(['description' => 'user.modified']));

        $this->assertMutationRejected(fn () => $fresh->touch());

        $this->assertOriginalEventIsIntact();
    }

    public function test_event_cannot_be_deleted_individually(): void
    {
        $activity = $this->recordEvent();

        $this->assertMutationRejected(fn () => $activity->delete());
        $this->assertMutationRejected(fn () => $activity->forceDelete());
        $this->assertMutationRejected(fn () => $activity->deleteQuietly());
        $this->assertMutationRejected(fn () => $activity->deleteOrFail());

        $this->assertOriginalEventIsIntact();
    }

    public function test_events_cannot_be_deleted_or_updated_massively(): void
    {
        $activity = $this->recordEvent();

        $this->assertMutationRejected(fn () => AuditActivity::query()->update(['description' => 'mass.updated']));
        $this->assertMutationRejected(fn () => AuditActivity::query()->delete());
        $this->assertMutationRejected(fn () => AuditActivity::query()->forceDelete());
        $this->assertMutationRejected(fn () => AuditActivity::query()->increment('id'));
        $this->assertMutationRejected(fn () => AuditActivity::query()->decrement('id'));
        $this->assertMutationRejected(fn () => AuditActivity::query()->touch());
        $this->assertMutationRejected(fn () => AuditActivity::query()->truncate());
        $this->assertMutationRejected(fn () => AuditActivity::query()->upsert(
            [['event_uuid' => (string) Str::uuid()]],
            ['event_uuid'],
        ));
        $this->assertMutationRejected(fn () => AuditActivity::query()->insert([
            ['event_uuid' => (string) Str::uuid()],
        ]));
        $this->assertMutationRejected(fn () => AuditActivity::destroy($activity->getKey()));
        $this->assertMutationRejected(fn () => AuditActivity::forceDestroy($activity->getKey()));

        $this->assertOriginalEventIsIntact();
    }

    public function test_event_cannot_be_created_directly_outside_the_audit_logger(): void
    {
        $attributes = [
            'log_name' => 'audit',
            'description' => 'user.created',
            'event_uuid' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
        ];

        $this->assertMutationRejected(fn () => AuditActivity::query()->create($attributes));
        $this->assertMutationRejected(fn () => AuditActivity::create($attributes));
        $this->assertMutationRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });
        $this->assertMutationRejected(fn () => AuditActivity::query()->insert([$attributes]));
        $this->assertMutationRejected(fn () => AuditActivity::query()->insertOrIgnore([$attributes]));

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_audit_logger_remains_the_only_supported_insertion_path(): void
    {
        $activity = $this->recordEvent();

        $this->assertSame('user.created', $activity->description);
        $this->assertDatabaseCount('activity_log', 1);
    }
}
