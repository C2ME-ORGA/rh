<?php

namespace Tests\Feature\Employees;

use App\Domains\Employees\Actions\CreateEmployee;
use App\Domains\Employees\Actions\UpdateEmployee;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\EmployeeAccountManager;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Exceptions\AuditTransactionException;
use App\Shared\Authorization\Enums\SystemRole;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

class EmployeeUserAssociationTest extends EmployeeTestCase
{
    public function test_association_is_optional_and_available_from_user_and_employee_models(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $user = $this->makeUser('employee@example.test', SystemRole::Employee);

        $this->assertNull($employee->user_id);
        $this->assertNull($employee->user);
        $this->assertNull($user->employee);

        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);

        $employee->refresh();
        $user->refresh();

        $this->assertTrue($employee->user?->is($user) ?? false);
        $this->assertTrue($user->employee?->is($employee) ?? false);
    }

    public function test_attach_and_detach_are_controlled_and_do_not_modify_user_role(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');
        $accountManager = app(EmployeeAccountManager::class);

        $this->assertNull($target->role_id);

        $accountManager->attach($employee, $target, $manager);

        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
        $this->assertNull($target->fresh()?->role_id);
        $this->assertSame(1, DB::table('activity_log')->count());

        $accountManager->detach($employee, $manager);

        $this->assertNull($employee->fresh()?->user_id);
        $this->assertSame(2, DB::table('activity_log')->count());

        $accountManager->detach($employee, $manager);

        $this->assertNull($employee->fresh()?->user_id);
        $this->assertNull($target->fresh()?->role_id);
        $this->assertNull($target->fresh()?->employee);
        $this->assertSame(2, DB::table('activity_log')->count());
    }

    public function test_attach_records_exactly_one_account_attached_audit_event_with_minimal_data(): void
    {
        $actor = $this->makeUser('actor-attach@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor, [
            'birth_name' => 'SecretBirthName',
            'first_names' => 'SecretFirstNames',
            'personal_email' => 'secret.employee@example.test',
        ]);
        $target = User::factory()->create([
            'name' => 'SecretAccountName',
            'email' => 'secret.account@example.test',
        ]);

        app(EmployeeAccountManager::class)->attach($employee, $target, $actor);

        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
        $this->assertSame(1, DB::table('activity_log')->count());

        $row = DB::table('activity_log')->firstOrFail();

        $this->assertMinimalAccountAuditEvent(
            row: $row,
            action: 'employees.account_attached',
            actor: $actor,
            employee: $employee,
            sensitiveValues: [
                'SecretBirthName',
                'SecretFirstNames',
                'secret.employee@example.test',
                'SecretAccountName',
                'secret.account@example.test',
            ],
        );
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_detach_records_exactly_one_account_detached_audit_event_with_minimal_data(): void
    {
        $actor = $this->makeUser('actor-detach@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor, [
            'birth_name' => 'DetachedBirthName',
            'first_names' => 'DetachedFirstNames',
            'personal_email' => 'detached.employee@example.test',
        ]);
        $target = User::factory()->create([
            'name' => 'DetachedAccountName',
            'email' => 'detached.account@example.test',
        ]);

        DB::table('employees')
            ->where('id', $employee->getKey())
            ->update(['user_id' => $target->getKey()]);

        app(EmployeeAccountManager::class)->detach($employee, $actor);

        $this->assertNull($employee->fresh()?->user_id);
        $this->assertSame(1, DB::table('activity_log')->count());

        $row = DB::table('activity_log')->firstOrFail();

        $this->assertMinimalAccountAuditEvent(
            row: $row,
            action: 'employees.account_detached',
            actor: $actor,
            employee: $employee,
            sensitiveValues: [
                'DetachedBirthName',
                'DetachedFirstNames',
                'detached.employee@example.test',
                'DetachedAccountName',
                'detached.account@example.test',
            ],
        );
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_detach_without_association_returns_employee_without_event(): void
    {
        $actor = $this->makeUser('actor-noop@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);

        $detached = app(EmployeeAccountManager::class)->detach($employee, $actor);

        $this->assertSame((int) $employee->getKey(), (int) $detached->getKey());
        $this->assertNull($detached->user_id);
        $this->assertNull($employee->fresh()?->user_id);
        $this->assertSame(0, DB::table('activity_log')->count());
        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_attach_audit_failure_rolls_back_association_and_propagates_exception(): void
    {
        $actor = $this->makeUser('actor-attach-failure@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $target = $this->makeUser('target-attach-failure@example.test');
        $logger = new class implements AuditLogger
        {
            public ?AuditEventData $recordedEvent = null;

            public function record(AuditEventData $event): void
            {
                $this->recordedEvent = $event;

                throw new RuntimeException('Audit indisponible');
            }
        };
        $this->app->instance(AuditLogger::class, $logger);

        try {
            app(EmployeeAccountManager::class)->attach($employee, $target, $actor);
            $this->fail('L’échec d’écriture Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $this->assertNull($employee->fresh()?->user_id);
        $this->assertSame(0, DB::table('activity_log')->count());
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertNotNull($logger->recordedEvent);
        $this->assertSame('employees.account_attached', $logger->recordedEvent->action);
    }

    public function test_detach_audit_failure_restores_association_and_propagates_exception(): void
    {
        $actor = $this->makeUser('actor-detach-failure@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $target = $this->makeUser('target-detach-failure@example.test');
        $logger = new class implements AuditLogger
        {
            public ?AuditEventData $recordedEvent = null;

            public function record(AuditEventData $event): void
            {
                $this->recordedEvent = $event;

                throw new RuntimeException('Audit indisponible');
            }
        };
        $this->app->instance(AuditLogger::class, $logger);

        DB::table('employees')
            ->where('id', $employee->getKey())
            ->update(['user_id' => $target->getKey()]);

        try {
            app(EmployeeAccountManager::class)->detach($employee, $actor);
            $this->fail('L’échec d’écriture Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
        $this->assertSame(0, DB::table('activity_log')->count());
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertNotNull($logger->recordedEvent);
        $this->assertSame('employees.account_detached', $logger->recordedEvent->action);
    }

    public function test_account_manager_refuses_external_transaction_without_modification(): void
    {
        $actor = $this->makeUser('actor-external@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $target = $this->makeUser('target-external@example.test');
        $associatedEmployee = $this->createEmployeeAs($actor);
        $associatedTarget = $this->makeUser('target-associated-external@example.test');
        $accountManager = app(EmployeeAccountManager::class);
        $accountManager->attach($associatedEmployee, $associatedTarget, $actor);
        $connection = DB::connection();

        $connection->beginTransaction();

        try {
            try {
                $accountManager->attach($employee, $target, $actor);
                $this->fail('Une transaction externe aurait dû être refusée pour l’association.');
            } catch (AuditTransactionException $exception) {
                $this->assertStringContainsString('Transaction externe active', $exception->getMessage());
            }

            $this->assertNull($employee->fresh()?->user_id);

            try {
                $accountManager->detach($associatedEmployee, $actor);
                $this->fail('Une transaction externe aurait dû être refusée pour la dissociation.');
            } catch (AuditTransactionException $exception) {
                $this->assertStringContainsString('Transaction externe active', $exception->getMessage());
            }

            $this->assertSame($associatedTarget->getKey(), $associatedEmployee->fresh()?->user_id);
            $this->assertSame(1, DB::table('activity_log')->count());
            $this->assertSame(1, $connection->transactionLevel());
        } finally {
            $connection->rollBack();
        }

        $this->assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_account_manager_requires_global_employees_update_permission(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test', SystemRole::Employee);
        $accountManager = app(EmployeeAccountManager::class);

        $unauthorizedActors = [
            $this->makeUser('employee-actor@example.test', SystemRole::Employee),
            $this->makeUser('technical-actor@example.test', SystemRole::TechnicalAdmin),
            $this->makeUser('no-role-actor@example.test'),
        ];

        foreach ($unauthorizedActors as $actor) {
            try {
                $accountManager->attach($employee, $target, $actor);
                $this->fail('Une association aurait dû être refusée.');
            } catch (AuthorizationException) {
                $this->assertNull($employee->fresh()?->user_id);
                $this->assertSame(0, DB::table('activity_log')->count());
                $this->assertSame(0, DB::connection()->transactionLevel());
            }
        }

        DB::table('employees')
            ->where('id', $employee->getKey())
            ->update(['user_id' => $target->getKey()]);

        foreach ($unauthorizedActors as $actor) {
            try {
                $accountManager->detach($employee, $actor);
                $this->fail('Une dissociation aurait dû être refusée.');
            } catch (AuthorizationException) {
                $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
                $this->assertSame(0, DB::table('activity_log')->count());
                $this->assertSame(0, DB::connection()->transactionLevel());
            }
        }
    }

    public function test_account_manager_rejects_unauthenticated_actor(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');

        $this->assertSame(0, DB::table('activity_log')->count());

        try {
            app(EmployeeAccountManager::class)->attach($employee, $target);
            $this->fail('Une association sans acteur authentifié aurait dû être refusée.');
        } catch (AuthorizationException) {
            $this->assertNull($employee->fresh()?->user_id);
            $this->assertSame(0, DB::table('activity_log')->count());
            $this->assertSame(0, DB::connection()->transactionLevel());
        }

        DB::table('employees')
            ->where('id', $employee->getKey())
            ->update(['user_id' => $target->getKey()]);

        try {
            app(EmployeeAccountManager::class)->detach($employee);
            $this->fail('Une dissociation sans acteur authentifié aurait dû être refusée.');
        } catch (AuthorizationException) {
            $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
            $this->assertSame(0, DB::table('activity_log')->count());
            $this->assertSame(0, DB::connection()->transactionLevel());
        }
    }

    public function test_account_manager_rejects_employee_already_associated(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $firstUser = $this->makeUser('first@example.test');
        $secondUser = $this->makeUser('second@example.test');
        $accountManager = app(EmployeeAccountManager::class);

        $accountManager->attach($employee, $firstUser, $manager);

        try {
            $accountManager->attach($employee, $secondUser, $manager);
            $this->fail('Un salarié déjà associé aurait dû être refusé.');
        } catch (LogicException) {
            $this->assertSame($firstUser->getKey(), $employee->fresh()?->user_id);
            $this->assertSame(1, DB::table('activity_log')->count());
            $this->assertSame(0, DB::connection()->transactionLevel());
        }
    }

    public function test_account_manager_rejects_user_already_associated_to_another_employee(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $firstEmployee = $this->createEmployeeAs($manager);
        $secondEmployee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');
        $accountManager = app(EmployeeAccountManager::class);

        $accountManager->attach($firstEmployee, $target, $manager);

        try {
            $accountManager->attach($secondEmployee, $target, $manager);
            $this->fail('Un utilisateur déjà associé aurait dû être refusé.');
        } catch (LogicException) {
            $this->assertNull($secondEmployee->fresh()?->user_id);
            $this->assertSame($firstEmployee->getKey(), $target->fresh()?->employee?->getKey());
            $this->assertSame(1, DB::table('activity_log')->count());
            $this->assertSame(0, DB::connection()->transactionLevel());
        }
    }

    public function test_account_manager_rejects_nonexistent_user(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $ghost = User::factory()->make();

        try {
            app(EmployeeAccountManager::class)->attach($employee, $ghost, $manager);
            $this->fail('Un utilisateur inexistant aurait dû être refusé.');
        } catch (ModelNotFoundException) {
            $this->assertNull($employee->fresh()?->user_id);
            $this->assertSame(0, DB::table('activity_log')->count());
            $this->assertSame(0, DB::connection()->transactionLevel());
        }
    }

    public function test_database_enforces_unique_association_and_user_foreign_key(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $firstEmployee = $this->createEmployeeAs($manager);
        $secondEmployee = $this->createEmployeeAs($manager);
        $user = $this->makeUser('target@example.test');

        app(EmployeeAccountManager::class)->attach($firstEmployee, $user, $manager);

        try {
            DB::table('employees')
                ->where('id', $secondEmployee->getKey())
                ->update(['user_id' => $user->getKey()]);
            $this->fail('La contrainte unique aurait dû refuser une seconde association.');
        } catch (QueryException) {
            $this->assertNull($secondEmployee->fresh()?->user_id);
        }

        try {
            DB::table('employees')
                ->where('id', $secondEmployee->getKey())
                ->update(['user_id' => 999_999]);
            $this->fail('La clé étrangère aurait dû refuser un utilisateur inexistant.');
        } catch (QueryException) {
            $this->assertNull($secondEmployee->fresh()?->user_id);
        }
    }

    public function test_deleting_user_preserves_employee_and_clears_association(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $user = $this->makeUser('employee@example.test', SystemRole::Employee);

        app(EmployeeAccountManager::class)->attach($employee, $user, $manager);
        $user->delete();

        $this->assertDatabaseMissing('users', ['id' => $user->getKey()]);
        $this->assertDatabaseHas('employees', [
            'id' => $employee->getKey(),
            'user_id' => null,
        ]);
        $this->assertNull($employee->fresh()?->user);
    }

    public function test_user_id_cannot_be_mass_assigned_or_changed_through_mass_updates(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');

        $employee->fill(['user_id' => $target->getKey()]);
        $this->assertNull($employee->user_id);

        try {
            Employee::query()
                ->whereKey($employee->getKey())
                ->update(['user_id' => $target->getKey()]);
            $this->fail('Une mise à jour de masse de user_id aurait dû être refusée.');
        } catch (LogicException) {
            $this->assertNull($employee->fresh()?->user_id);
        }

        try {
            Employee::query()
                ->whereKey($employee->getKey())
                ->increment('dependents_count', 1, ['user_id' => $target->getKey()]);
            $this->fail('Un incrément de masse modifiant user_id aurait dû être refusé.');
        } catch (LogicException) {
            $this->assertNull($employee->fresh()?->user_id);
        }
    }

    public function test_create_and_update_actions_reject_user_id_payloads(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $target = $this->makeUser('target@example.test');

        try {
            app(CreateEmployee::class)->execute([
                ...$this->employeeData(),
                'user_id' => $target->getKey(),
            ], $manager);
            $this->fail('La création avec user_id aurait dû être refusée.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user_id', $exception->errors());
        }

        $this->assertSame(0, Employee::query()->count());

        $employee = $this->createEmployeeAs($manager);

        try {
            app(UpdateEmployee::class)->execute($employee, [
                'city' => 'Paris',
                'user_id' => $target->getKey(),
            ], $manager);
            $this->fail('La modification avec user_id aurait dû être refusée.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user_id', $exception->errors());
        }

        $this->assertSame('Lyon', $employee->fresh()?->city);
        $this->assertNull($employee->fresh()?->user_id);
    }

    public function test_returned_models_use_the_controlled_connection_and_persist_changes(): void
    {
        $actor = $this->makeUser('actor-connection@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $target = $this->makeUser('target-connection@example.test');
        $accountManager = app(EmployeeAccountManager::class);
        $connection = DB::connection();
        $connectionName = $connection->getName();

        $attached = $accountManager->attach($employee, $target, $actor);

        $this->assertSame($connectionName, $attached->getConnectionName());
        $this->assertSame($connection, $attached->getConnection());
        $this->assertSame($target->getKey(), $attached->user_id);
        $this->assertSame($target->getKey(), $attached->refresh()->user_id);
        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
        $this->assertSame(1, DB::table('activity_log')->count());
        $this->assertSame(0, $connection->transactionLevel());

        $detached = $accountManager->detach($attached, $actor);

        $this->assertSame($connectionName, $detached->getConnectionName());
        $this->assertSame($connection, $detached->getConnection());
        $this->assertNull($detached->user_id);
        $this->assertNull($detached->refresh()->user_id);
        $this->assertNull($employee->fresh()?->user_id);
        $this->assertSame(2, DB::table('activity_log')->count());
        $this->assertSame(0, $connection->transactionLevel());

        $alreadyDetached = $accountManager->detach($detached, $actor);

        $this->assertSame($connectionName, $alreadyDetached->getConnectionName());
        $this->assertSame($connection, $alreadyDetached->getConnection());
        $this->assertNull($alreadyDetached->user_id);
        $this->assertSame(2, DB::table('activity_log')->count());
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function test_returned_models_stay_bound_to_the_audit_connection_when_default_connection_changes(): void
    {
        $actor = $this->makeUser('actor-default-switch@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $target = $this->makeUser('target-default-switch@example.test');
        $originalDefaultConnection = DB::getDefaultConnection();
        $connectionName = DB::connection()->getName();
        $previousConnectionConfig = config('database.connections.audit_default_switch');

        config()->set('database.connections.audit_default_switch', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('audit_default_switch');

        $attached = app(EmployeeAccountManager::class)->attach($employee, $target, $actor);

        try {
            DB::setDefaultConnection('audit_default_switch');

            $this->assertSame($connectionName, $attached->getConnectionName());
            $this->assertSame($target->getKey(), $attached->refresh()->user_id);
            $this->assertSame($target->getKey(), $attached->fresh()?->user_id);
        } finally {
            DB::setDefaultConnection($originalDefaultConnection);
            DB::purge('audit_default_switch');
            config()->set('database.connections.audit_default_switch', $previousConnectionConfig);
        }

        $this->assertSame($connectionName, $attached->getConnectionName());
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertSame(1, DB::table('activity_log')->count());
    }

    public function test_account_manager_uses_the_provided_audit_connection_when_it_differs_from_default(): void
    {
        $actor = $this->makeUser('actor-custom-audit@example.test', SystemRole::Management);
        $employee = $this->createEmployeeAs($actor);
        $target = $this->makeUser('target-custom-audit@example.test');
        $previousConnectionConfig = config('database.connections.account_audit');
        $defaultConnectionName = DB::connection()->getName();

        config()->set('database.connections.account_audit', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('account_audit');

        $auditConnection = DB::connection('account_audit');
        $auditConnection->statement('create table users (id integer primary key, name text not null)');
        $auditConnection->statement('create table employees (id integer primary key, user_id integer null, updated_at text null)');
        $auditConnection->table('users')->insert([
            'id' => $target->getKey(),
            'name' => $target->name,
        ]);
        $auditConnection->table('employees')->insert([
            'id' => $employee->getKey(),
            'user_id' => null,
            'updated_at' => null,
        ]);

        $auditTransactions = new class($auditConnection) implements AuditTransactionManager
        {
            /** @var list<AuditEventData> */
            public array $events = [];

            public function __construct(
                private readonly Connection $connection,
            ) {}

            public function run(
                Closure $operation,
                Closure $successEvent,
                Closure|AuditEventData|null $failureEvent = null,
                ConnectionInterface|string|null $connection = null,
            ): mixed {
                $this->connection->beginTransaction();

                try {
                    $result = $operation($this->connection);
                    $event = $successEvent($result);
                    $this->events[] = $event;
                    $this->connection->commit();

                    return $result;
                } catch (Throwable $exception) {
                    if ($this->connection->transactionLevel() > 0) {
                        $this->connection->rollBack();
                    }

                    throw $exception;
                }
            }

            public function recordFailure(
                AuditEventData $failureEvent,
                ConnectionInterface|string|null $connection = null,
            ): void {}
        };
        $this->app->instance(AuditTransactionManager::class, $auditTransactions);

        try {
            $accountManager = app(EmployeeAccountManager::class);

            $attached = $accountManager->attach($employee, $target, $actor);

            $this->assertSame('account_audit', $attached->getConnectionName());
            $this->assertSame($auditConnection, $attached->getConnection());
            $this->assertSame($target->getKey(), $attached->user_id);
            $this->assertSame(
                $target->getKey(),
                (int) $auditConnection->table('employees')->where('id', $employee->getKey())->value('user_id'),
            );
            $this->assertNull(
                DB::connection($defaultConnectionName)->table('employees')->where('id', $employee->getKey())->value('user_id'),
            );
            $this->assertSame(0, $auditConnection->transactionLevel());
            $this->assertSame(0, DB::connection($defaultConnectionName)->transactionLevel());
            $this->assertCount(1, $auditTransactions->events);
            $this->assertSame('employees.account_attached', $auditTransactions->events[0]->action);

            $detached = $accountManager->detach($attached, $actor);

            $this->assertSame('account_audit', $detached->getConnectionName());
            $this->assertSame($auditConnection, $detached->getConnection());
            $this->assertNull($detached->user_id);
            $this->assertNull($auditConnection->table('employees')->where('id', $employee->getKey())->value('user_id'));
            $this->assertSame(0, $auditConnection->transactionLevel());
            $this->assertCount(2, $auditTransactions->events);
            $this->assertSame('employees.account_detached', $auditTransactions->events[1]->action);

            $alreadyDetached = $accountManager->detach($detached, $actor);

            $this->assertSame('account_audit', $alreadyDetached->getConnectionName());
            $this->assertSame($auditConnection, $alreadyDetached->getConnection());
            $this->assertNull($alreadyDetached->user_id);
            $this->assertSame(0, $auditConnection->transactionLevel());
            $this->assertCount(2, $auditTransactions->events);
        } finally {
            DB::purge('account_audit');
            config()->set('database.connections.account_audit', $previousConnectionConfig);
        }
    }

    public function test_account_manager_writes_inside_a_database_transaction(): void
    {
        $manager = $this->makeUser(role: SystemRole::Management);
        $employee = $this->createEmployeeAs($manager);
        $target = $this->makeUser('target@example.test');
        $transactionLevel = null;

        DB::listen(function ($query) use (&$transactionLevel): void {
            if (str_starts_with(strtolower($query->sql), 'update "employees"')) {
                $transactionLevel = DB::transactionLevel();
            }
        });

        app(EmployeeAccountManager::class)->attach($employee, $target, $manager);

        $this->assertNotNull($transactionLevel);
        $this->assertSame(1, $transactionLevel);
        $this->assertSame($target->getKey(), $employee->fresh()?->user_id);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertSame(1, DB::table('activity_log')->count());
    }

    /**
     * @param  list<string>  $sensitiveValues
     */
    private function assertMinimalAccountAuditEvent(
        object $row,
        string $action,
        User $actor,
        Employee $employee,
        array $sensitiveValues,
    ): void {
        $properties = $this->decodeProperties((string) $row->properties);
        $keys = array_keys($properties);
        sort($keys, SORT_STRING);

        $this->assertSame($action, $row->description);
        $this->assertSame('audit', $row->log_name);
        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $actor->getKey(), (int) $row->causer_id);
        $this->assertSame(Employee::class, $row->subject_type);
        $this->assertSame((int) $employee->getKey(), (int) $row->subject_id);
        $this->assertNull($row->event);
        $this->assertNull($row->attribute_changes);
        $this->assertSame([
            'actor_type',
            'failure_reason',
            'ip_address',
            'outcome',
        ], $keys);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertNull($properties['failure_reason']);

        if ($properties['ip_address'] !== null) {
            $this->assertIsString($properties['ip_address']);
            $this->assertNotFalse(filter_var($properties['ip_address'], FILTER_VALIDATE_IP));
        }

        $this->assertIsString($row->correlation_id);
        $this->assertTrue(Str::isUuid($row->correlation_id));

        $serialized = json_encode((array) $row, JSON_THROW_ON_ERROR);

        foreach ($sensitiveValues as $sensitiveValue) {
            $this->assertStringNotContainsString($sensitiveValue, $serialized);
        }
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
