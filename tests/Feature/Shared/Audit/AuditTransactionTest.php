<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Models\AuditActivity;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AuditTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_logger_uses_the_default_connection_and_commits_with_business_transaction(): void
    {
        $connection = DB::connection();
        $activity = new AuditActivity;

        $this->assertSame($connection->getName(), $activity->getConnection()->getName());
        $this->assertSame($connection->getPdo(), $activity->getConnection()->getPdo());

        DB::connection($connection->getName())->transaction(function () use ($connection): void {
            $user = User::factory()->create();

            $this->app->make(AuditLogger::class)->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                subjectType: User::class,
                subjectId: (int) $user->getKey(),
                correlationId: (string) Str::uuid(),
            ));

            $this->assertSame(1, DB::connection($connection->getName())->table('activity_log')->count());
        });

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'subject_type' => User::class,
        ]);
    }

    public function test_business_operation_and_audit_roll_back_together_on_same_connection(): void
    {
        $connection = DB::connection();

        try {
            DB::connection($connection->getName())->transaction(function (): void {
                User::factory()->create();

                $this->app->make(AuditLogger::class)->record(new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ));

                $this->assertDatabaseCount('activity_log', 1);

                throw new RuntimeException('Simulated business failure');
            });

            $this->fail('La transaction métier doit propager son exception.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated business failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_audit_write_failure_aborts_business_transaction_without_masking_exception(): void
    {
        $eventUuid = (string) Str::uuid();

        $this->app->make(AuditLogger::class)->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        $connection = DB::connection();
        $exceptionRaised = false;

        try {
            DB::connection($connection->getName())->transaction(function () use ($eventUuid): void {
                User::factory()->create();

                $this->app->make(AuditLogger::class)->record(new AuditEventData(
                    action: 'user.updated',
                    actorType: AuditActorType::System,
                    eventUuid: $eventUuid,
                ));
            });
        } catch (QueryException $exception) {
            $exceptionRaised = true;
            $this->assertStringContainsString('activity_log', $exception->getMessage());
        }

        $this->assertTrue($exceptionRaised);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 1);
    }
}
