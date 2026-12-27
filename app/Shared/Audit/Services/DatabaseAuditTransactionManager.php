<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Exceptions\AuditConfigurationException;
use App\Shared\Audit\Exceptions\AuditTransactionException;
use App\Shared\Audit\Support\AuditConfigurationGuard;
use App\Shared\Audit\Support\AuditConnectionGuard;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Audit\Support\AuditEventValidator;
use App\Shared\Audit\Support\AuditTransactionContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

final class DatabaseAuditTransactionManager implements AuditTransactionManager
{
    public function __construct(
        private readonly AuditLogger $logger,
        private readonly AuditConfigurationGuard $configuration,
        private readonly AuditConnectionGuard $connections,
        private readonly AuditTransactionContext $transactionContext,
        private readonly AuditContext $auditContext,
    ) {}

    public function run(
        Closure $operation,
        Closure $successEvent,
        Closure|AuditEventData|null $failureEvent = null,
        ConnectionInterface|string|null $connection = null,
    ): mixed {
        $this->configuration->assertSafe();
        $requestedConnection = $this->requestedConnectionName($connection);
        $connectionName = $this->connections->assertAuditConnection($requestedConnection);
        $database = $this->controlledConnection($connection, $connectionName);

        $this->connections->assertNoActiveTransactions($connectionName, 'AuditTransactionManager::run()');

        if ($failureEvent instanceof AuditEventData) {
            AuditEventValidator::assertFailureEvent($failureEvent);
        }

        $this->transactionContext->begin($connectionName);

        $businessException = null;
        $rollbackFailure = null;
        $auditEventAction = null;

        try {
            $this->transactionContext->runManagerAction(
                fn () => $database->beginTransaction(),
            );

            $this->assertManagedTransactionIsIntact($database, $connectionName);

            $result = $operation($database);

            $this->assertManagedTransactionIsIntact($database, $connectionName);

            $event = $successEvent($result);
            $auditEventAction = $event->action;

            AuditEventValidator::assertSuccessEvent($event);
            $this->logger->record($event);

            $this->assertManagedTransactionIsIntact($database, $connectionName);

            $this->transactionContext->runManagerAction(
                fn () => $database->commit(),
            );

            if ($database->transactionLevel() !== 0) {
                throw new AuditTransactionException(
                    'La transaction Audit contrôlée n’est pas revenue au niveau 0 après validation.',
                );
            }

            return $result;
        } catch (Throwable $exception) {
            $businessException = $exception;
            $rollbackFailure = $this->rollBackManagedTransaction($database);
        } finally {
            $this->transactionContext->end();
        }

        if ($rollbackFailure !== null && $rollbackFailure !== $businessException) {
            $rollbackContext = [
                'incident_code' => AuditIncidentCode::AuditRollbackFailed->value,
                'transaction_stage' => 'run.rollback',
                'connection' => $connectionName,
                'rollback_status' => 'failed',
                'operation_status' => 'failed',
                'exception_class' => $rollbackFailure::class,
                'business_exception_class' => $businessException::class,
            ];

            $rollbackCorrelationId = $this->correlationId(
                $failureEvent instanceof AuditEventData ? $failureEvent : null,
            );

            if ($rollbackCorrelationId !== null) {
                $rollbackContext['correlation_id'] = $rollbackCorrelationId;
            }

            Log::critical('Échec critique du rollback de la transaction Audit contrôlée.', $rollbackContext);

            $this->reportIncident(
                AuditIncidentCode::AuditRollbackFailed,
                $auditEventAction
                    ?? ($failureEvent instanceof AuditEventData ? $failureEvent->action : 'audit.transaction'),
                $rollbackFailure,
                $rollbackCorrelationId,
            );
        }

        if (
            $businessException instanceof AuditTransactionException
            || $businessException instanceof AuditConfigurationException
        ) {
            $this->reportIncident(
                AuditIncidentCode::AuditCorruptionDetected,
                $auditEventAction
                    ?? ($failureEvent instanceof AuditEventData ? $failureEvent->action : 'audit.transaction'),
                $businessException,
                $this->correlationId(
                    $failureEvent instanceof AuditEventData ? $failureEvent : null,
                ),
            );
        }

        if ($failureEvent !== null) {
            $this->recordFailureAfterRollback($failureEvent, $businessException, $connectionName);
        }

        throw $businessException;
    }

    public function recordFailure(
        AuditEventData $failureEvent,
        ConnectionInterface|string|null $connection = null,
    ): void {
        try {
            $this->writeFailureEvent($failureEvent, $connection);
        } catch (Throwable $exception) {
            $this->reportCriticalFailure(
                $failureEvent,
                $exception,
                stage: 'record_failure.audit_write',
            );
            $this->reportIncident(
                AuditIncidentCode::AuditFailureEventRecordingFailed,
                $failureEvent->action,
                $exception,
                $this->correlationId($failureEvent),
            );
            throw $exception;
        }
    }

    private function recordFailureAfterRollback(
        Closure|AuditEventData $failureEvent,
        Throwable $businessException,
        string $connectionName,
    ): void {
        $resolvedEvent = null;

        try {
            $resolvedEvent = $failureEvent instanceof AuditEventData
                ? $failureEvent
                : $failureEvent($businessException);

            if (! $resolvedEvent instanceof AuditEventData) {
                throw new UnexpectedValueException(
                    'La fabrique d’événement Audit d’échec doit retourner une instance de AuditEventData.',
                );
            }

            $this->writeFailureEvent($resolvedEvent, $connectionName);
        } catch (Throwable $auditException) {
            $failureAction = $resolvedEvent instanceof AuditEventData
                ? $resolvedEvent->action
                : 'audit.failure_event';

            $this->reportCriticalFailure(
                $resolvedEvent,
                $auditException,
                $businessException,
                stage: 'run.failure_event_write',
                rollbackStatus: 'completed',
            );
            $this->reportIncident(
                AuditIncidentCode::AuditFailureEventRecordingFailed,
                $failureAction,
                $auditException,
                $this->correlationId(
                    $resolvedEvent instanceof AuditEventData ? $resolvedEvent : null,
                ),
            );
        }
    }

    private function writeFailureEvent(AuditEventData $failureEvent, ConnectionInterface|string|null $connection): void
    {
        AuditEventValidator::assertFailureEvent($failureEvent);
        $this->configuration->assertSafe();

        $requestedConnection = $this->requestedConnectionName($connection);
        $connectionName = $this->connections->assertAuditConnection($requestedConnection);
        $database = $this->controlledConnection($connection, $connectionName);

        $this->connections->assertNoActiveTransactions(
            $connectionName,
            'AuditTransactionManager::recordFailure()',
        );

        $this->transactionContext->begin($connectionName);

        try {
            $this->transactionContext->runManagerAction(
                fn () => $database->beginTransaction(),
            );

            $this->assertManagedTransactionIsIntact($database, $connectionName);
            $this->logger->record($failureEvent);
            $this->assertManagedTransactionIsIntact($database, $connectionName);

            $this->transactionContext->runManagerAction(
                fn () => $database->commit(),
            );

            if ($database->transactionLevel() !== 0) {
                throw new AuditTransactionException(
                    'La transaction Audit d’échec n’est pas revenue au niveau 0 après validation.',
                );
            }
        } catch (Throwable $exception) {
            $rollbackFailure = $this->rollBackManagedTransaction($database);

            if ($rollbackFailure !== null && $rollbackFailure !== $exception) {
                $rollbackContext = [
                    'incident_code' => AuditIncidentCode::AuditRollbackFailed->value,
                    'transaction_stage' => 'failure_event.rollback',
                    'connection' => $connectionName,
                    'rollback_status' => 'failed',
                    'operation_status' => 'failed',
                    'exception_class' => $rollbackFailure::class,
                    'audit_exception_class' => $exception::class,
                    'audit_event_uuid' => $failureEvent->eventUuid,
                    'audit_action' => $failureEvent->action,
                    'failure_reason' => $failureEvent->failureReason?->value,
                ];

                $rollbackCorrelationId = $this->correlationId($failureEvent);

                if ($rollbackCorrelationId !== null) {
                    $rollbackContext['correlation_id'] = $rollbackCorrelationId;
                }

                Log::critical('Échec critique du rollback de la transaction Audit d’échec.', $rollbackContext);

                $this->reportIncident(
                    AuditIncidentCode::AuditRollbackFailed,
                    $failureEvent->action,
                    $rollbackFailure,
                    $rollbackCorrelationId,
                );
            }

            if (
                $exception instanceof AuditTransactionException
                || $exception instanceof AuditConfigurationException
            ) {
                $this->reportIncident(
                    AuditIncidentCode::AuditCorruptionDetected,
                    $failureEvent->action,
                    $exception,
                    $this->correlationId($failureEvent),
                );
            }

            throw $exception;
        } finally {
            $this->transactionContext->end();
        }
    }

    private function controlledConnection(
        ConnectionInterface|string|null $connection,
        string $connectionName,
    ): Connection {
        $database = DB::connection($connectionName);

        if ($connection instanceof Connection && $connection !== $database) {
            throw new AuditConfigurationException(
                'Configuration Audit dangereuse : la connexion transmise n’est pas l’instance canonique '
                ."de la connexion Audit {$connectionName}.",
            );
        }

        return $database;
    }

    private function requestedConnectionName(ConnectionInterface|string|null $connection): ?string
    {
        if ($connection instanceof ConnectionInterface) {
            if (! $connection instanceof Connection) {
                throw new AuditConfigurationException(
                    'Configuration Audit dangereuse : la connexion transmise doit être une connexion Laravel contrôlable.',
                );
            }

            return $connection->getName();
        }

        return $connection;
    }

    private function assertManagedTransactionIsIntact(Connection $database, string $connectionName): void
    {
        if ($this->transactionContext->controlledConnectionName() !== $connectionName) {
            throw new AuditTransactionException(
                'Le contexte transactionnel Audit ne correspond plus à la connexion contrôlée.',
            );
        }

        if ($database->transactionLevel() !== 1) {
            throw new AuditTransactionException(
                'La transaction Audit contrôlée doit rester au niveau 1 pendant l’opération métier '
                ."(niveau actuel : {$database->transactionLevel()}).",
            );
        }

        if (! $database->getPdo()->inTransaction()) {
            throw new AuditTransactionException(
                'La transaction PDO sous-jacente n’est plus active alors que la transaction Audit contrôlée est ouverte.',
            );
        }

        $this->connections->assertOnlyConnectionHasActiveTransaction($connectionName);
    }

    private function rollBackManagedTransaction(Connection $database): ?Throwable
    {
        if ($database->transactionLevel() === 0) {
            return null;
        }

        try {
            $this->transactionContext->runManagerAction(
                fn () => $database->rollBack(0),
            );

            return null;
        } catch (Throwable $exception) {
            return $exception;
        }
    }

    private function reportCriticalFailure(
        ?AuditEventData $event,
        Throwable $auditException,
        ?Throwable $businessException = null,
        string $stage = 'failure_event.write',
        ?string $rollbackStatus = null,
    ): void {
        $context = [
            'incident_code' => AuditIncidentCode::AuditFailureEventRecordingFailed->value,
            'transaction_stage' => $stage,
            'audit_event_uuid' => $event?->eventUuid,
            'audit_action' => $event?->action,
            'failure_reason' => $event?->failureReason?->value,
            'exception_class' => $auditException::class,
        ];

        if ($rollbackStatus !== null) {
            $context['rollback_status'] = $rollbackStatus;
        }

        if ($businessException !== null) {
            $context['business_exception_class'] = $businessException::class;
        }

        $correlationId = $this->correlationId($event);

        if ($correlationId !== null) {
            $context['correlation_id'] = $correlationId;
        }

        Log::critical(
            'Échec critique de l’Audit : impossible d’enregistrer un événement d’échec.',
            $context,
        );
    }

    private function correlationId(?AuditEventData $event = null): ?string
    {
        return $event?->correlationId ?? $this->auditContext->current();
    }

    private function reportIncident(
        AuditIncidentCode $code,
        ?string $action,
        ?Throwable $exception = null,
        ?string $correlationId = null,
    ): void {
        try {
            app(AuditIncidentReporter::class)->report(AuditIncident::critical(
                code: $code,
                action: $action ?? 'audit.transaction',
                summary: $exception === null
                    ? null
                    : 'Exception technique : '.class_basename($exception).'.',
                correlationId: $correlationId,
            ));
        } catch (Throwable $alertException) {
            Log::warning('audit_alert_reporter_unavailable', [
                'incident_code' => $code->value,
                'exception_class' => $alertException::class,
            ]);
        }
    }
}
