<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Models\AuditActivity;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class AuditInsertionSecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validActivityAttributes(): array
    {
        return [
            'log_name' => 'audit',
            'description' => 'user.created',
            'event_uuid' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
        ];
    }

    /**
     * @param  callable(): mixed  $operation
     */
    private function assertInsertionRejected(callable $operation): void
    {
        try {
            $operation();

            $this->fail('Une insertion Audit directe doit être refusée.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Audit', $exception->getMessage());
        }
    }

    private function logger(): AuditLogger
    {
        return $this->app->make(AuditLogger::class);
    }

    public function test_old_public_insertion_window_method_is_removed_and_cannot_create_event(): void
    {
        $this->assertFalse(method_exists(AuditActivity::class, 'createThroughAuditLogger'));
        $this->assertFalse(method_exists(AuditActivity::class, 'isInsertionAuthorized'));

        $attributes = $this->validActivityAttributes();
        $error = null;

        try {
            AuditActivity::createThroughAuditLogger(static function () use ($attributes): void {
                $activity = new AuditActivity;
                $activity->forceFill($attributes);
                $activity->save();
            });
        } catch (\BadMethodCallException $caught) {
            $error = $caught;
        }

        $this->assertInstanceOf(\BadMethodCallException::class, $error);
        $this->assertStringContainsString('createThroughAuditLogger', $error->getMessage());
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_direct_eloquent_creation_remains_refused(): void
    {
        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(fn () => AuditActivity::create($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->create($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insert($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertOrIgnore($attributes));
        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_audit_logger_insertion_works(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'log_name' => 'audit',
        ]);
    }

    public function test_exception_during_insertion_leaves_no_residual_authorization(): void
    {
        $eventUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        $exception = null;

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.updated',
                actorType: AuditActorType::System,
                eventUuid: $eventUuid,
            ));
        } catch (QueryException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertDatabaseCount('activity_log', 1);

        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));

        $this->logger()->record(new AuditEventData(
            action: 'user.deleted',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 2);
    }

    public function test_second_operation_cannot_profit_from_a_previous_authorization(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });
        $this->assertInsertionRejected(fn () => AuditActivity::create($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));

        $this->assertDatabaseCount('activity_log', 1);

        $this->logger()->record(new AuditEventData(
            action: 'user.updated',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 2);
    }
}
