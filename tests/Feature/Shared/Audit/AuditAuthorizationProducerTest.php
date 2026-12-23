<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\ActorNotAuthorizedException;
use App\Shared\Authorization\Exceptions\RoleAlreadyAssignedException;
use App\Shared\Authorization\Exceptions\RoleNotAssignedException;
use App\Shared\Authorization\Exceptions\SelfRoleModificationException;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Services\BootstrapTechnicalAdminService;
use App\Shared\Authorization\Services\RoleAssignmentService;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class AuditAuthorizationProducerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();
        $this->seed(AuthorizationSeeder::class);
    }

    public function test_role_assignment_change_and_removal_emit_events_without_role_metadata(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'audit-admin@example.test');
        $target = User::factory()->create(['email' => 'audit-target@example.test']);
        $this->actingAs($actor);

        $service = $this->app->make(RoleAssignmentService::class);
        $updated = $service->assign($target, SystemRole::Management);
        $service->change($updated, SystemRole::Employee);
        $service->remove($updated);

        $this->assertDatabaseCount('activity_log', 3);

        $expectedActions = [
            ['authorization.role_assigned', 'assign'],
            ['authorization.role_changed', 'change'],
            ['authorization.role_removed', 'remove'],
        ];
        $rows = DB::table('activity_log')->orderBy('id')->get();

        foreach ($expectedActions as $index => [$action, $operation]) {
            $row = $rows[$index];
            $properties = $this->decodeProperties($row->properties);
            $keys = array_keys($properties);
            sort($keys, SORT_STRING);

            $this->assertSame($action, $row->description);
            $this->assertSame('audit', $row->log_name);
            $this->assertSame((new User)->getMorphClass(), $row->causer_type);
            $this->assertSame((int) $actor->getKey(), (int) $row->causer_id);
            $this->assertSame(User::class, $row->subject_type);
            $this->assertSame((int) $target->getKey(), (int) $row->subject_id);
            $this->assertNull($row->attribute_changes);
            $this->assertNull($row->event);
            $this->assertSame(
                ['actor_type', 'failure_reason', 'ip_address', 'operation', 'outcome', 'source'],
                $keys,
            );
            $this->assertSame('user', $properties['actor_type']);
            $this->assertSame('success', $properties['outcome']);
            $this->assertNull($properties['failure_reason']);
            $this->assertSame('web', $properties['source']);
            $this->assertSame($operation, $properties['operation']);

            $serializedProperties = json_encode($properties, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('Direction', $serializedProperties);
            $this->assertStringNotContainsString('management', $serializedProperties);
            $this->assertStringNotContainsString('employee', $serializedProperties);
            $this->assertStringNotContainsString('technical_admin', $serializedProperties);
        }
    }

    public function test_refused_role_mutations_emit_no_event(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'audit-refusal-admin@example.test');
        $targetWithRole = $this->userWithRole(SystemRole::Management, 'audit-refusal-target@example.test');
        $targetWithoutRole = User::factory()->create(['email' => 'audit-refusal-empty@example.test']);
        $this->actingAs($actor);

        $service = $this->app->make(RoleAssignmentService::class);

        foreach ([
            fn () => $service->assign($targetWithRole, SystemRole::Employee),
            fn () => $service->remove($targetWithoutRole),
            fn () => $service->remove($actor),
        ] as $operation) {
            try {
                $operation();
                $this->fail('La mutation refusée aurait dû lever une exception.');
            } catch (RoleAlreadyAssignedException|RoleNotAssignedException|ActorNotAuthorizedException|SelfRoleModificationException) {
                $this->assertDatabaseCount('activity_log', 0);
            }
        }

        $this->assertSame(
            $this->roleId(SystemRole::Management),
            (int) $targetWithRole->fresh()?->role_id,
        );
        $this->assertNull($targetWithoutRole->fresh()?->role_id);
        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), (int) $actor->fresh()?->role_id);
    }

    public function test_role_mutation_rolls_back_when_audit_write_fails(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'audit-failure-admin@example.test');
        $target = User::factory()->create(['email' => 'audit-failure-target@example.test']);
        $this->actingAs($actor);
        $this->app->instance(AuditLogger::class, $this->throwingLogger());

        try {
            $this->app->make(RoleAssignmentService::class)->assign($target, SystemRole::Management);
            $this->fail('L’échec d’écriture Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $this->assertNull($target->fresh()?->role_id);
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_role_mutation_retries_concurrency_conflicts_and_emits_one_event(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'audit-retry-admin@example.test');
        $target = User::factory()->create(['email' => 'audit-retry-target@example.test']);
        $this->actingAs($actor);
        $updateAttempts = 0;

        DB::listen(function ($query) use (&$updateAttempts): void {
            if (str_starts_with(strtolower($query->sql), 'update "users"')) {
                $updateAttempts++;

                if ($updateAttempts === 1) {
                    throw new RuntimeException('Deadlock found when trying to get lock');
                }
            }
        });

        $updated = $this->app->make(RoleAssignmentService::class)
            ->assign($target, SystemRole::Management);

        $this->assertSame(2, $updateAttempts);
        $this->assertSame($this->roleId(SystemRole::Management), (int) $updated->role_id);
        $this->assertSame($this->roleId(SystemRole::Management), (int) $target->fresh()?->role_id);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', ['description' => 'authorization.role_assigned']);
    }

    public function test_bootstrap_records_role_assignment_as_system_cli_event(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap-audit@example.test']);
        $technicalAdminRoleId = $this->roleId(SystemRole::TechnicalAdmin);

        $updated = $this->app->make(BootstrapTechnicalAdminService::class)
            ->bootstrap($target->email);

        $this->assertSame($technicalAdminRoleId, (int) $updated->role_id);
        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);
        $keys = array_keys($properties);
        sort($keys, SORT_STRING);

        $this->assertSame('authorization.role_assigned', $row->description);
        $this->assertNull($row->causer_type);
        $this->assertNull($row->causer_id);
        $this->assertSame(User::class, $row->subject_type);
        $this->assertSame((int) $target->getKey(), (int) $row->subject_id);
        $this->assertNull($row->attribute_changes);
        $this->assertSame(
            ['actor_type', 'failure_reason', 'ip_address', 'operation', 'outcome', 'source'],
            $keys,
        );
        $this->assertSame('system', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertNull($properties['failure_reason']);
        $this->assertNull($properties['ip_address']);
        $this->assertSame('cli', $properties['source']);
        $this->assertSame('assign', $properties['operation']);

        $serializedProperties = json_encode($properties, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('technical_admin', $serializedProperties);
        $this->assertStringNotContainsString('Administrateur technique', $serializedProperties);
    }

    public function test_bootstrap_rolls_back_when_audit_write_fails(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap-audit-failure@example.test']);
        $this->app->instance(AuditLogger::class, $this->throwingLogger());

        try {
            $this->app->make(BootstrapTechnicalAdminService::class)->bootstrap($target->email);
            $this->fail('L’échec d’écriture Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $this->assertNull($target->fresh()?->role_id);
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    private function userWithRole(SystemRole $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->role_id = $this->roleId($role);
        $user->save();

        return $user;
    }

    private function roleId(SystemRole $role): int
    {
        return (int) Role::query()
            ->where('code', $role->value)
            ->firstOrFail()
            ->getKey();
    }

    private function throwingLogger(): AuditLogger
    {
        return new class implements AuditLogger
        {
            public function record(AuditEventData $event): void
            {
                throw new RuntimeException('Audit indisponible');
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeProperties(string $properties): array
    {
        $decoded = json_decode($properties, true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }
}
