<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Exceptions\AuditConfigurationException;
use App\Shared\Audit\Exceptions\AuditTransactionException;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Audit\Support\AuditTransactionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use PDOException;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class AuditTransactionalReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase ouvre une transaction de test englobante. Les tests
        // du contrat transactionnel doivent partir d'un niveau racine 0 pour
        // vérifier les refus de transactions externes.
        $connection = DB::connection();

        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    private function logger(): AuditLogger
    {
        return $this->app->make(AuditLogger::class);
    }

    private function manager(): AuditTransactionManager
    {
        return $this->app->make(AuditTransactionManager::class);
    }

    /**
     * @param  array<string, scalar|null>  $properties
     */
    private function failureEvent(
        string $action = 'user.created',
        AuditFailureReason $reason = AuditFailureReason::OperationFailed,
        ?string $eventUuid = null,
        array $properties = [],
        ?string $correlationId = null,
    ): AuditEventData {
        return new AuditEventData(
            action: $action,
            actorType: AuditActorType::System,
            outcome: AuditOutcome::Failure,
            failureReason: $reason,
            correlationId: $correlationId,
            eventUuid: $eventUuid,
            properties: $properties,
        );
    }

    public function test_successful_business_operation_and_audit_event_commit_together(): void
    {
        $controlledConnection = null;

        $user = $this->manager()->run(
            operation: function (ConnectionInterface $connection) use (&$controlledConnection): User {
                $controlledConnection = $connection;

                return User::factory()->create();
            },
            successEvent: function (User $created): AuditEventData {
                return new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    subjectType: User::class,
                    subjectId: (int) $created->getKey(),
                    properties: [
                        'source' => 'api',
                        'operation' => 'create',
                    ],
                );
            },
        );

        $this->assertInstanceOf(User::class, $user);
        $this->assertInstanceOf(ConnectionInterface::class, $controlledConnection);
        $this->assertSame(DB::connection(), $controlledConnection);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'subject_type' => User::class,
            'subject_id' => $user->getKey(),
        ]);
    }

    public function test_business_operation_writes_through_the_explicit_controlled_connection(): void
    {
        $createdId = $this->manager()->run(
            operation: function (ConnectionInterface $connection): int {
                $this->assertSame(DB::connection(), $connection);
                $this->assertSame(1, $connection->transactionLevel());

                return $connection->table('users')->insertGetId([
                    'name' => 'Controlled User',
                    'email' => 'controlled@example.test',
                    'password' => 'hashed-password',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            },
            successEvent: fn (int $id): AuditEventData => new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                subjectType: User::class,
                subjectId: $id,
            ),
        );

        $this->assertGreaterThan(0, $createdId);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'subject_id' => $createdId,
        ]);
    }

    public function test_audit_write_failure_rolls_back_business_operation_and_propagates_exception(): void
    {
        $duplicateUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $duplicateUuid,
        ));

        $caught = null;

        try {
            $this->manager()->run(
                operation: fn (): User => User::factory()->create(),
                successEvent: fn (User $user): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    subjectType: User::class,
                    subjectId: (int) $user->getKey(),
                    eventUuid: $duplicateUuid,
                ),
            );
        } catch (QueryException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_operation_failure_rolls_back_business_data_then_records_failure_event_independently(): void
    {
        $baselineTransactionLevel = DB::connection()->transactionLevel();
        $operationRan = false;
        $failureFactoryRanAtLevel = null;

        try {
            $this->manager()->run(
                operation: function () use ($baselineTransactionLevel, &$operationRan): never {
                    $operationRan = true;
                    $this->assertSame($baselineTransactionLevel + 1, DB::connection()->transactionLevel());
                    User::factory()->create();

                    throw new RuntimeException('Simulated business failure');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: function (Throwable $exception) use (&$failureFactoryRanAtLevel): AuditEventData {
                    $failureFactoryRanAtLevel = DB::connection()->transactionLevel();

                    $this->assertSame('Simulated business failure', $exception->getMessage());

                    return $this->failureEvent(
                        properties: ['source' => 'api'],
                    );
                },
            );

            $this->fail('L’exception métier doit être propagée.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated business failure', $exception->getMessage());
        }

        $this->assertTrue($operationRan);
        $this->assertSame($baselineTransactionLevel, $failureFactoryRanAtLevel);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = json_decode((string) $row->properties, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('failure', $properties['outcome']);
        $this->assertSame('operation_failed', $properties['failure_reason']);
        $this->assertSame('api', $properties['source']);
        $this->assertTrue(Str::isUuid($row->event_uuid));
        $this->assertTrue(Str::isUuid($row->correlation_id));
    }

    public function test_failure_event_recording_failure_is_logged_critical_and_original_exception_propagates(): void
    {
        $correlationId = (string) Str::uuid();
        $entries = [];
        $this->captureLogs($entries);

        $duplicateUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $duplicateUuid,
        ));

        $caught = null;

        try {
            $this->manager()->run(
                operation: function (): never {
                    User::factory()->create();

                    throw new RuntimeException('Business operation failed');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: $this->failureEvent(
                    eventUuid: $duplicateUuid,
                    correlationId: $correlationId,
                ),
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Business operation failed', $caught->getMessage());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 1);

        $log = $this->singleCriticalLog($entries);

        $this->assertStringContainsString('Audit', $log['message']);
        $this->assertSame([
            'incident_code' => 'audit_failure_event_recording_failed',
            'transaction_stage' => 'run.failure_event_write',
            'audit_event_uuid' => $duplicateUuid,
            'audit_action' => 'user.created',
            'failure_reason' => 'operation_failed',
            'exception_class' => UniqueConstraintViolationException::class,
            'rollback_status' => 'completed',
            'business_exception_class' => RuntimeException::class,
            'correlation_id' => $correlationId,
        ], $log['context']);
        $this->assertNoThrowableInLog($entries);
    }

    public function test_standalone_failure_recording_failure_is_logged_critical_and_rethrown(): void
    {
        $correlationId = (string) Str::uuid();
        $entries = [];
        $this->captureLogs($entries);

        $duplicateUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $duplicateUuid,
        ));

        $caught = null;

        try {
            $this->manager()->recordFailure($this->failureEvent(
                eventUuid: $duplicateUuid,
                correlationId: $correlationId,
            ));
        } catch (QueryException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertDatabaseCount('activity_log', 1);

        $log = $this->singleCriticalLog($entries);

        $this->assertStringContainsString('Audit', $log['message']);
        $this->assertSame('audit_failure_event_recording_failed', $log['context']['incident_code']);
        $this->assertSame('record_failure.audit_write', $log['context']['transaction_stage']);
        $this->assertSame($caught::class, $log['context']['exception_class']);
        $this->assertSame($correlationId, $log['context']['correlation_id']);
        $this->assertArrayNotHasKey('rollback_status', $log['context']);
        $this->assertArrayNotHasKey('business_exception_class', $log['context']);
        $this->assertArrayNotHasKey('exception', $log['context']);
        $this->assertArrayNotHasKey('business_exception', $log['context']);
        $this->assertNoThrowableInLog($entries);
    }

    public function test_failure_event_recording_failure_log_omits_sensitive_business_exception_message_and_payload(): void
    {
        $correlationId = (string) Str::uuid();
        $businessSecret = 'password=SuperSecretBusiness-9383';
        $businessException = new RuntimeException($businessSecret);
        $entries = [];
        $this->captureLogs($entries);

        $duplicateUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $duplicateUuid,
        ));

        $caught = null;

        try {
            $this->manager()->run(
                operation: function () use ($businessException): never {
                    throw $businessException;
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: $this->failureEvent(
                    eventUuid: $duplicateUuid,
                    correlationId: $correlationId,
                ),
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($businessException, $caught);
        $this->assertStringContainsString($businessSecret, $caught->getMessage());

        $log = $this->singleCriticalLog($entries);
        $serialized = $this->serializeLog($log);

        $this->assertSame([
            'incident_code',
            'transaction_stage',
            'audit_event_uuid',
            'audit_action',
            'failure_reason',
            'exception_class',
            'rollback_status',
            'business_exception_class',
            'correlation_id',
        ], array_keys($log['context']));
        $this->assertTrue(is_a($log['context']['exception_class'], QueryException::class, true));
        $this->assertSame($businessException::class, $log['context']['business_exception_class']);
        $this->assertSame($correlationId, $log['context']['correlation_id']);
        $this->assertStringNotContainsString($businessSecret, $serialized);
        $this->assertStringNotContainsString('SQLSTATE', $serialized);
        $this->assertStringNotContainsString('activity_log', $serialized);
        $this->assertArrayNotHasKey('exception', $log['context']);
        $this->assertArrayNotHasKey('business_exception', $log['context']);
        $this->assertArrayNotHasKey('message', $log['context']);
        $this->assertArrayNotHasKey('trace', $log['context']);
        $this->assertNoThrowableInLog($entries);
    }

    public function test_run_logs_rollback_failure_without_exception_payload_and_propagates_business_exception(): void
    {
        $connectionName = DB::connection()->getName();
        $correlationId = (string) Str::uuid();
        $businessSecret = 'password=SuperSecretBusinessRollback-9385';
        $rollbackSecret = 'Rollback secret 9386';
        $businessException = new RuntimeException($businessSecret);
        $rollbackException = new PDOException($rollbackSecret);
        $entries = [];
        $this->captureLogs($entries);

        $caught = null;

        $this->app->make(AuditContext::class)->runWith(
            $correlationId,
            function () use (&$caught, $businessException, $rollbackException): void {
                $this->withFailingRollbackConnection(
                    $rollbackException,
                    function () use (&$caught, $businessException): void {
                        try {
                            $this->manager()->run(
                                operation: function () use ($businessException): never {
                                    throw $businessException;
                                },
                                successEvent: fn (): AuditEventData => new AuditEventData(
                                    action: 'user.created',
                                    actorType: AuditActorType::System,
                                ),
                                failureEvent: null,
                            );
                        } catch (Throwable $exception) {
                            $caught = $exception;
                        }
                    },
                );
            },
        );

        $this->assertSame($businessException, $caught);

        $log = $this->singleCriticalLog($entries);

        $this->assertStringContainsString('rollback de la transaction Audit contrôlée', $log['message']);
        $this->assertSame([
            'incident_code' => 'audit_rollback_failed',
            'transaction_stage' => 'run.rollback',
            'connection' => $connectionName,
            'rollback_status' => 'failed',
            'operation_status' => 'failed',
            'exception_class' => PDOException::class,
            'business_exception_class' => $businessException::class,
            'correlation_id' => $correlationId,
        ], $log['context']);

        $serialized = $this->serializeLog($log);

        $this->assertStringNotContainsString($businessSecret, $serialized);
        $this->assertStringNotContainsString($rollbackSecret, $serialized);
        $this->assertNoThrowableInLog($entries);
    }

    public function test_record_failure_logs_audit_write_failure_and_rollback_failure_with_distinct_classes(): void
    {
        $correlationId = (string) Str::uuid();
        $auditSecret = 'password=SuperSecretAuditWrite-9387';
        $rollbackSecret = 'Rollback failure secret 9388';
        $auditException = new RuntimeException($auditSecret);
        $rollbackException = new PDOException($rollbackSecret);
        $event = $this->failureEvent(
            eventUuid: (string) Str::uuid(),
            correlationId: $correlationId,
        );

        $this->app->instance(AuditLogger::class, new class($auditException) implements AuditLogger
        {
            public function __construct(
                private readonly Throwable $exception,
            ) {}

            public function record(AuditEventData $event): void
            {
                throw $this->exception;
            }
        });

        $entries = [];
        $this->captureLogs($entries);

        $caught = null;

        $this->withFailingRollbackConnection(
            $rollbackException,
            function () use (&$caught, $event): void {
                try {
                    $this->manager()->recordFailure($event);
                } catch (Throwable $exception) {
                    $caught = $exception;
                }
            },
        );

        $this->assertSame($auditException, $caught);

        $criticalLogs = $this->criticalLogs($entries);
        $this->assertCount(2, $criticalLogs);

        $rollbackLog = $this->criticalLogWithStage($criticalLogs, 'failure_event.rollback');
        $this->assertSame('audit_rollback_failed', $rollbackLog['context']['incident_code']);
        $this->assertSame(DB::connection()->getName(), $rollbackLog['context']['connection']);
        $this->assertSame('failed', $rollbackLog['context']['rollback_status']);
        $this->assertSame('failed', $rollbackLog['context']['operation_status']);
        $this->assertSame(PDOException::class, $rollbackLog['context']['exception_class']);
        $this->assertSame($auditException::class, $rollbackLog['context']['audit_exception_class']);
        $this->assertSame($event->eventUuid, $rollbackLog['context']['audit_event_uuid']);
        $this->assertSame($event->action, $rollbackLog['context']['audit_action']);
        $this->assertSame('operation_failed', $rollbackLog['context']['failure_reason']);
        $this->assertSame($correlationId, $rollbackLog['context']['correlation_id']);

        $writeLog = $this->criticalLogWithStage($criticalLogs, 'record_failure.audit_write');
        $this->assertSame('audit_failure_event_recording_failed', $writeLog['context']['incident_code']);
        $this->assertSame($auditException::class, $writeLog['context']['exception_class']);
        $this->assertSame($correlationId, $writeLog['context']['correlation_id']);
        $this->assertArrayNotHasKey('rollback_status', $writeLog['context']);

        foreach ([$rollbackLog, $writeLog] as $log) {
            $this->assertArrayNotHasKey('exception', $log['context']);
            $this->assertArrayNotHasKey('business_exception', $log['context']);
            $this->assertArrayNotHasKey('message', $log['context']);
            $this->assertArrayNotHasKey('trace', $log['context']);
            $this->assertArrayNotHasKey('previous', $log['context']);
        }

        $serialized = $this->serializeLog($rollbackLog).$this->serializeLog($writeLog);

        $this->assertStringNotContainsString($auditSecret, $serialized);
        $this->assertStringNotContainsString($rollbackSecret, $serialized);
        $this->assertNoThrowableInLog($entries);
    }

    public function test_failure_event_rejects_a_success_event_and_does_not_run_the_business_operation(): void
    {
        $operationRan = false;

        try {
            $this->manager()->run(
                operation: function () use (&$operationRan): never {
                    $operationRan = true;

                    throw new RuntimeException('Should not run');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
            );

            $this->fail('Un événement de succès ne doit pas être accepté comme événement d’échec.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('échec', $exception->getMessage());
        }

        $this->assertFalse($operationRan);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_success_event_must_be_a_success_outcome_and_failure_is_not_masked(): void
    {
        try {
            $this->manager()->run(
                operation: fn (): User => User::factory()->create(),
                successEvent: fn (User $user): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    subjectType: User::class,
                    subjectId: (int) $user->getKey(),
                    outcome: AuditOutcome::Failure,
                    failureReason: AuditFailureReason::OperationFailed,
                ),
            );

            $this->fail('Un événement en échec ne doit pas être enregistré comme succès dans la transaction.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('success', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_nested_transactions_use_savepoints_and_roll_back_inner_business_and_audit_together(): void
    {
        $outerCorrelationId = (string) Str::uuid();

        DB::transaction(function () use ($outerCorrelationId): void {
            $outerUser = User::factory()->create();

            $this->logger()->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                subjectType: User::class,
                subjectId: (int) $outerUser->getKey(),
                correlationId: $outerCorrelationId,
            ));

            try {
                DB::transaction(function (): void {
                    $innerUser = User::factory()->create();

                    $this->logger()->record(new AuditEventData(
                        action: 'user.updated',
                        actorType: AuditActorType::System,
                        subjectType: User::class,
                        subjectId: (int) $innerUser->getKey(),
                    ));

                    $this->assertDatabaseCount('users', 2);
                    $this->assertDatabaseCount('activity_log', 2);

                    throw new RuntimeException('Inner transaction failure');
                });
            } catch (RuntimeException $exception) {
                $this->assertSame('Inner transaction failure', $exception->getMessage());
            }

            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('activity_log', 1);
            $this->assertDatabaseHas('activity_log', [
                'description' => 'user.created',
                'correlation_id' => $outerCorrelationId,
            ]);
        });

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseMissing('activity_log', ['description' => 'user.updated']);
    }

    public function test_run_refuses_external_transaction_before_running_operation_or_failure_event(): void
    {
        $external = DB::connection();
        $external->beginTransaction();

        $operationRan = false;
        $failureFactoryRan = false;
        $caught = null;

        try {
            $this->manager()->run(
                operation: function (ConnectionInterface $connection) use (&$operationRan): User {
                    $operationRan = true;

                    return User::factory()->create();
                },
                successEvent: fn (User $user): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    subjectType: User::class,
                    subjectId: (int) $user->getKey(),
                ),
                failureEvent: function (Throwable $exception) use (&$failureFactoryRan): AuditEventData {
                    $failureFactoryRan = true;

                    return $this->failureEvent();
                },
            );

            $this->fail('run() doit refuser une transaction externe déjà active.');
        } catch (AuditTransactionException $exception) {
            $caught = $exception;
        } finally {
            $this->assertSame(1, $external->transactionLevel());
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('activity_log', 0);
            $external->rollBack();
        }

        $this->assertInstanceOf(AuditTransactionException::class, $caught);
        $this->assertStringContainsString('Transaction externe active', $caught->getMessage());
        $this->assertStringContainsString('recordFailure()', $caught->getMessage());
        $this->assertFalse($operationRan);
        $this->assertFalse($failureFactoryRan);
        $this->assertSame(0, $external->transactionLevel());
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_record_failure_is_refused_inside_active_transaction_and_persists_after_full_rollback(): void
    {
        $external = DB::connection();
        $external->beginTransaction();

        $external->table('users')->insert([
            'name' => 'Rolled Back User',
            'email' => 'rolled-back@example.test',
            'password' => 'hashed-password',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $caught = null;

        try {
            $this->manager()->recordFailure($this->failureEvent());
        } catch (AuditTransactionException $exception) {
            $caught = $exception;
        } finally {
            $this->assertSame(1, $external->transactionLevel());
            $this->assertDatabaseCount('activity_log', 0);
            $external->rollBack();
        }

        $this->assertInstanceOf(AuditTransactionException::class, $caught);
        $this->assertStringContainsString('recordFailure()', $caught->getMessage());
        $this->assertSame(0, $external->transactionLevel());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('activity_log', 0);

        $this->manager()->recordFailure($this->failureEvent());

        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'log_name' => 'audit',
        ]);
    }

    public function test_operation_cannot_commit_or_rollback_the_managed_root_transaction(): void
    {
        foreach (['commit', 'rollBack'] as $attemptedClosure) {
            $caught = null;

            try {
                $this->manager()->run(
                    operation: function (ConnectionInterface $connection) use ($attemptedClosure): User {
                        $user = User::factory()->create();

                        if ($attemptedClosure === 'commit') {
                            $connection->commit();
                        } else {
                            $connection->rollBack();
                        }

                        return $user;
                    },
                    successEvent: fn (User $user): AuditEventData => new AuditEventData(
                        action: 'user.created',
                        actorType: AuditActorType::System,
                        subjectType: User::class,
                        subjectId: (int) $user->getKey(),
                    ),
                );

                $this->fail("L’opération métier ne doit pas pouvoir appeler {$attemptedClosure}() sur la transaction racine.");
            } catch (AuditTransactionException $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(AuditTransactionException::class, $caught);
            $this->assertStringContainsString('transaction racine', $caught->getMessage());
            $this->assertSame(0, DB::connection()->transactionLevel());
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('activity_log', 0);
        }
    }

    public function test_multi_connection_business_operation_is_refused_before_any_write_on_the_other_connection(): void
    {
        $previousConnection = config('database.connections.audit_other');

        config()->set('database.connections.audit_other', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('audit_other');

        $otherConnection = DB::connection('audit_other');
        $otherConnection->statement('create table other_records (id integer primary key autoincrement, name text not null)');

        try {
            $caught = null;

            try {
                $this->manager()->run(
                    operation: function (ConnectionInterface $connection) use ($otherConnection): User {
                        User::factory()->create();

                        $otherConnection->table('other_records')->insert([
                            'name' => 'forbidden cross-connection write',
                        ]);

                        return User::query()->firstOrFail();
                    },
                    successEvent: fn (User $user): AuditEventData => new AuditEventData(
                        action: 'user.created',
                        actorType: AuditActorType::System,
                        subjectType: User::class,
                        subjectId: (int) $user->getKey(),
                    ),
                );

                $this->fail('Une opération métier multi-connexions doit être refusée.');
            } catch (AuditTransactionException $exception) {
                $caught = $exception;
            }

            $this->assertInstanceOf(AuditTransactionException::class, $caught);
            $this->assertStringContainsString('Opération multi-connexions refusée', $caught->getMessage());
            $this->assertSame(0, DB::connection()->transactionLevel());
            $this->assertSame(0, $otherConnection->transactionLevel());
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('activity_log', 0);
            $this->assertSame(0, $otherConnection->table('other_records')->count());
        } finally {
            DB::purge('audit_other');
            config()->set('database.connections.audit_other', $previousConnection);
        }
    }

    public function test_multiple_connections_are_refused_for_transactional_audit_writes(): void
    {
        $previousConnection = config('database.connections.audit_other');

        config()->set('database.connections.audit_other', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('audit_other');

        try {
            try {
                $this->manager()->run(
                    operation: fn (): User => User::factory()->create(),
                    successEvent: fn (User $user): AuditEventData => new AuditEventData(
                        action: 'user.created',
                        actorType: AuditActorType::System,
                        subjectType: User::class,
                        subjectId: (int) $user->getKey(),
                    ),
                    connection: 'audit_other',
                );

                $this->fail('Une connexion différente de la connexion Audit doit être refusée.');
            } catch (AuditConfigurationException $exception) {
                $this->assertStringContainsString('même connexion', $exception->getMessage());
            }

            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('activity_log', 0);

            $secondConnection = DB::connection('audit_other');
            $secondConnection->beginTransaction();

            try {
                $this->logger()->record(new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ));

                $this->fail('Une transaction active sur une autre connexion doit être refusée.');
            } catch (AuditConfigurationException $exception) {
                $this->assertStringContainsString('transaction est active sur la connexion audit_other', $exception->getMessage());
            } finally {
                $secondConnection->rollBack();
            }

            $secondConnection->beginTransaction();

            try {
                DB::connection()->beginTransaction();

                try {
                    $this->logger()->record(new AuditEventData(
                        action: 'user.created',
                        actorType: AuditActorType::System,
                    ));

                    $this->fail('Des transactions simultanées sur plusieurs connexions doivent être refusées.');
                } catch (AuditConfigurationException $exception) {
                    $this->assertStringContainsString('plusieurs connexions', $exception->getMessage());
                } finally {
                    DB::connection()->rollBack();
                }
            } finally {
                $secondConnection->rollBack();
            }
        } finally {
            DB::purge('audit_other');
            config()->set('database.connections.audit_other', $previousConnection);
        }

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_standalone_record_failure_persists_after_business_rollback(): void
    {
        try {
            DB::transaction(function (): never {
                User::factory()->create();

                throw new RuntimeException('Rollback before failure audit');
            });
        } catch (RuntimeException) {
            // Expected business rollback.
        }

        $this->assertDatabaseCount('users', 0);

        $this->manager()->recordFailure($this->failureEvent());

        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', ['description' => 'user.created']);
    }

    public function test_transaction_context_is_closed_after_success_and_every_failure_path(): void
    {
        $context = $this->app->make(AuditTransactionContext::class);
        $this->assertFalse($context->isActive());

        $this->manager()->run(
            operation: fn (): User => User::factory()->create(),
            successEvent: fn (User $user): AuditEventData => new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                subjectType: User::class,
                subjectId: (int) $user->getKey(),
            ),
        );
        $this->assertFalse($context->isActive());
        $this->assertDatabaseCount('activity_log', 1);

        $businessFailure = null;

        try {
            $this->manager()->run(
                operation: function (): never {
                    User::factory()->create();

                    throw new RuntimeException('Business failure for context closure');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: $this->failureEvent(),
            );
        } catch (RuntimeException $exception) {
            $businessFailure = $exception;
        }
        $this->assertInstanceOf(RuntimeException::class, $businessFailure);
        $this->assertSame('Business failure for context closure', $businessFailure->getMessage());
        $this->assertFalse($context->isActive());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 2);

        $duplicateUuid = (string) Str::uuid();
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $duplicateUuid,
        ));
        $this->assertDatabaseCount('activity_log', 3);

        $auditWriteFailure = null;

        try {
            $this->manager()->run(
                operation: fn (): User => User::factory()->create(),
                successEvent: fn (User $user): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    subjectType: User::class,
                    subjectId: (int) $user->getKey(),
                    eventUuid: $duplicateUuid,
                ),
            );
        } catch (QueryException $exception) {
            $auditWriteFailure = $exception;
        }
        $this->assertInstanceOf(QueryException::class, $auditWriteFailure);
        $this->assertFalse($context->isActive());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 3);

        $businessFailureWithFailingAudit = null;

        try {
            $this->manager()->run(
                operation: function (): never {
                    throw new RuntimeException('Business failure with failing failure audit');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: $this->failureEvent(eventUuid: $duplicateUuid),
            );
        } catch (RuntimeException $exception) {
            $businessFailureWithFailingAudit = $exception;
        }
        $this->assertInstanceOf(RuntimeException::class, $businessFailureWithFailingAudit);
        $this->assertSame('Business failure with failing failure audit', $businessFailureWithFailingAudit->getMessage());
        $this->assertFalse($context->isActive());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('activity_log', 3);

        $refusedFailureEvent = $this->failureEvent();
        $refusedFailureException = null;

        DB::connection()->beginTransaction();

        try {
            $this->manager()->recordFailure($refusedFailureEvent);
        } catch (AuditTransactionException $exception) {
            $refusedFailureException = $exception;
        } finally {
            $this->assertSame(1, DB::connection()->transactionLevel());
            $this->assertDatabaseCount('activity_log', 3);
            $this->assertDatabaseMissing('activity_log', ['event_uuid' => $refusedFailureEvent->eventUuid]);
            DB::connection()->rollBack();
        }

        $this->assertInstanceOf(AuditTransactionException::class, $refusedFailureException);
        $this->assertStringContainsString('recordFailure()', $refusedFailureException->getMessage());
        $this->assertFalse($context->isActive());
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertDatabaseMissing('activity_log', ['event_uuid' => $refusedFailureEvent->eventUuid]);

        $this->manager()->recordFailure($this->failureEvent());
        $this->assertFalse($context->isActive());
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertDatabaseCount('activity_log', 4);
    }

    public function test_failure_event_never_contains_the_business_exception_message(): void
    {
        try {
            $this->manager()->run(
                operation: function (): never {
                    throw new RuntimeException('password=SuperSecretToken123');
                },
                successEvent: fn (): AuditEventData => new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ),
                failureEvent: fn (Throwable $exception): AuditEventData => $this->failureEvent(
                    reason: AuditFailureReason::TechnicalError,
                    properties: ['source' => 'api'],
                ),
            );
        } catch (RuntimeException) {
            // Expected propagation.
        }

        $row = DB::table('activity_log')->firstOrFail();
        $serialized = json_encode($row, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('SuperSecretToken123', $serialized);
        $this->assertStringNotContainsString('password', $serialized);
        $this->assertSame('technical_error', json_decode((string) $row->properties, true, flags: JSON_THROW_ON_ERROR)['failure_reason']);
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries
     */
    private function captureLogs(array &$entries): void
    {
        $logger = Mockery::mock();
        $logger->shouldIgnoreMissing();

        foreach (['critical', 'error', 'warning'] as $level) {
            $logger->shouldReceive($level)->andReturnUsing(
                function (string $message, array $context = []) use (&$entries, $level): void {
                    $entries[] = [
                        'level' => $level,
                        'message' => $message,
                        'context' => $context,
                    ];
                },
            );
        }

        Log::swap($logger);
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function criticalLogs(array $entries): array
    {
        return array_values(array_filter(
            $entries,
            fn (array $entry): bool => $entry['level'] === 'critical',
        ));
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private function singleCriticalLog(array $entries): array
    {
        $criticalLogs = $this->criticalLogs($entries);

        $this->assertCount(1, $criticalLogs);

        return $criticalLogs[0];
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $criticalLogs
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private function criticalLogWithStage(array $criticalLogs, string $stage): array
    {
        $matchingLogs = array_values(array_filter(
            $criticalLogs,
            fn (array $log): bool => ($log['context']['transaction_stage'] ?? null) === $stage,
        ));

        $this->assertCount(1, $matchingLogs);

        return $matchingLogs[0];
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries
     */
    private function assertNoThrowableInLog(array $entries): void
    {
        array_walk_recursive($entries, function (mixed $value, string|int $key): void {
            $this->assertNotInstanceOf(Throwable::class, $value);
        });
    }

    /**
     * @param  array{level: string, message: string, context: array<string, mixed>}  $log
     */
    private function serializeLog(array $log): string
    {
        return json_encode([
            'message' => $log['message'],
            'context' => $log['context'],
        ], JSON_THROW_ON_ERROR);
    }

    private function withFailingRollbackConnection(Throwable $rollbackException, callable $callback): void
    {
        $databaseManager = $this->app->make('db');
        $connectionsProperty = new ReflectionProperty($databaseManager, 'connections');
        $connections = $connectionsProperty->getValue($databaseManager);

        $originalConnection = DB::connection();
        $connectionName = $originalConnection->getName();

        $failingConnection = new class($originalConnection->getPdo(), $originalConnection->getDatabaseName(), $originalConnection->getTablePrefix(), $originalConnection->getConfig()) extends SQLiteConnection
        {
            public ?Throwable $rollbackException = null;

            public function rollBack($toLevel = null)
            {
                if ($this->rollbackException !== null) {
                    throw $this->rollbackException;
                }

                parent::rollBack($toLevel);
            }
        };
        $failingConnection->rollbackException = $rollbackException;

        $connections[$connectionName] = $failingConnection;
        $connectionsProperty->setValue($databaseManager, $connections);

        try {
            $callback();
        } finally {
            if ($originalConnection->getPdo()->inTransaction()) {
                $originalConnection->getPdo()->rollBack();
            }

            $connections[$connectionName] = $originalConnection;
            $connectionsProperty->setValue($databaseManager, $connections);
        }
    }
}
