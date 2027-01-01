<?php

namespace Tests\Support\Concurrency;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationIdempotencyConflictException;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Services\NotificationChannelExecutor;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use App\Shared\Notifications\Services\NotificationMaintenanceService;
use App\Shared\Notifications\Services\NotificationPayloadLoader;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use App\Shared\Notifications\Support\NotificationReconciliationException;
use App\Shared\Notifications\Support\NotificationReconciliationResolution;
use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use PDOException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Tests\Support\SqlIntegration\SqlServerGuard;
use Throwable;

final class WorkerEntryPoint
{
    /**
     * @param  list<string>  $arguments
     */
    public static function run(array $arguments): int
    {
        $spec = null;
        $connectionId = null;
        $startedAt = hrtime(true);
        $result = 'worker_error';
        $errorCode = 'worker_error';
        $data = [];
        $exitCode = 1;

        try {
            if (PHP_SAPI !== 'cli' || count($arguments) !== 2 || ! is_string($arguments[1])) {
                throw new RuntimeException('Entrée CLI invalide.');
            }

            $spec = self::readSpec($arguments[1]);
            $application = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $application->make(ConsoleKernel::class)->bootstrap();

            $runtimeConfig = [
                'queue.default' => 'sync',
                'cache.default' => 'array',
                'session.driver' => 'array',
                'notifications.reconciliation.stale_after_seconds' => $spec['stale_after_seconds'],
            ];

            if (! str_starts_with($spec['scenario_code'], 'E-')) {
                $runtimeConfig['mail.default'] = 'array';
            }

            config()->set($runtimeConfig);

            $guard = SqlServerGuard::fromEnvironment();
            $connection = DB::connection();
            $identity = $guard->verifyPdo($connection->getPdo());
            $guard->assertConfiguration(
                (string) config('database.default'),
                $connection->getDriverName(),
                $connection->getDatabaseName(),
            );

            if (
                $identity['engine'] !== $spec['engine']
                || $identity['version'] !== $spec['engine_version']
            ) {
                throw new RuntimeException('Le worker est connecté à une cible SQL inattendue.');
            }

            $connectionId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;

            if ($connectionId < 1) {
                throw new RuntimeException('Identifiant de connexion SQL invalide.');
            }

            if (str_starts_with($spec['scenario_code'], 'D-')) {
                SqlStatementProbe::install($connection->getPdo());
            }

            $barrier = new ProcessBarrier($spec['directory']);
            $barrier->arriveAndWait(
                gate: $spec['boot_gate'],
                participant: $spec['worker_id'],
                metadata: [
                    'pid' => getmypid(),
                    'connection_id' => $connectionId,
                ],
                timeoutSeconds: $spec['timeout_seconds'],
            );

            [$result, $data, $errorCode] = self::execute($spec, $barrier, $connectionId);
            $exitCode = $errorCode === null ? 0 : 1;
        } catch (Throwable $exception) {
            $errorCode = self::safeErrorCode($exception);
        }

        if (! is_array($spec)) {
            $spec = [
                'scenario_id' => 'unknown',
                'worker_id' => 'unknown',
                'operation' => 'unknown',
            ];
        }

        $durationMilliseconds = max(0, (hrtime(true) - $startedAt) / 1_000_000);

        try {
            $output = json_encode([
                'scenario_id' => $spec['scenario_id'],
                'worker_id' => $spec['worker_id'],
                'operation' => $spec['operation'],
                'result' => $result,
                'error_code' => $errorCode,
                'duration_ms' => round($durationMilliseconds, 3),
                'pid' => getmypid(),
                'connection_id' => $connectionId,
                'data' => $data,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            $output = '{"scenario_id":"unknown","worker_id":"unknown","operation":"unknown","result":"serialization_error","error_code":"serialization_error","duration_ms":0,"pid":0,"connection_id":0,"data":[]}';
            $exitCode = 1;
        }

        fwrite(STDOUT, $output.PHP_EOL);

        return $exitCode;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function execute(
        array $spec,
        ProcessBarrier $barrier,
        int $connectionId,
    ): array {
        $parameters = $spec['parameters'];
        $workerId = $spec['worker_id'];
        $timeout = $spec['timeout_seconds'];

        return match ($spec['operation']) {
            'claim' => self::claim(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'register_idempotency' => self::registerIdempotency($spec, $parameters),
            'claim_pause_then_guard' => self::claimPauseThenGuard(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'maintenance' => self::maintenance(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'resolve_uncertain_command' => self::resolveUncertainCommand(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'dispatch_due' => self::dispatchDue($parameters),
            'claim_mark_pause' => self::claimMarkPause(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'claim_mark_pause_finalize' => self::claimMarkPauseFinalize(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'claim_mark_pause_race' => self::claimMarkPauseRace(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'deadlock_pair' => self::deadlockPair(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'maintenance_lock_race' => self::maintenanceLockRace(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'reserve_pause_publication' => self::reservePausePublication(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'finalize_with_process_sql_failure' => self::finalizeWithProcessSqlFailure($parameters),
            'finalize_claim' => self::finalizeClaim(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'resolve_uncertain' => self::resolveUncertain(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'reconcile_stale' => self::reconcileStale(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'unique_insert_race' => self::uniqueInsertRace(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'claim_then_sql_failure' => self::claimThenSqlFailure($parameters),
            'finalize_then_distribution_update_failure' => self::finalizeThenDistributionUpdateFailure($parameters),
            'claim_deadlock' => self::claimDeadlock(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'resolution_deadlock' => self::resolutionDeadlock(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'reconciliation_lock_blocker' => self::reconciliationLockBlocker(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'connection_loss_transaction' => self::connectionLossTransaction(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'connection_witness' => self::connectionWitness(
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'lock_holder' => self::lockHolder(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'lock_timeout_victim' => self::lockTimeoutVictim($parameters, $connectionId),
            'rollback_then_reclaim' => self::rollbackThenReclaim($parameters, $connectionId),
            'email_execute_pause_then_finalize' => self::emailExecutePauseThenFinalize(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'email_execute_then_finalize_with_sql_failure' => self::emailExecuteThenFinalizeWithSqlFailure($parameters),
            'storage_replace' => self::storageReplace($parameters),
            default => throw new RuntimeException('Opération de worker non autorisée.'),
        };
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claim(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        self::arriveAtOptionalGate($parameters, 'race_gate', $barrier, $workerId, $connectionId, $timeout);

        $claim = app(NotificationDistributionClaimer::class)->claim(self::uuid($parameters, 'distribution_id'));

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', [], null];
        }

        return [
            'claimed',
            [
                'distribution_id' => $claim->distributionId,
                'attempt_id' => $claim->attemptId,
                'attempt_number' => $claim->attemptNumber,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function registerIdempotency(array $spec, array $parameters): array
    {
        $iterations = self::integer($parameters, 'iterations', 1, 100);
        $variant = self::string($parameters, 'variant');
        $key = self::string($parameters, 'idempotency_key');
        $userId = self::integer($parameters, 'user_id', 1, PHP_INT_MAX);

        if (! in_array($variant, ['same', 'A', 'B'], true)) {
            throw new RuntimeException('Variante d’idempotence invalide.');
        }

        $outcomes = [];
        $requestIds = [];
        $conflicts = 0;

        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            try {
                $registered = app(NotificationRegistry::class)->register(
                    self::requestDataForWorker(
                        [
                            'idempotency_key' => $key,
                            'user_id' => $userId,
                        ],
                        $variant === 'same' ? 'A' : $variant,
                    ),
                    null,
                );
                $outcome = $registered->outcome->value;
                $requestIds[$registered->requestId] = true;
                $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
            } catch (NotificationIdempotencyConflictException) {
                $conflicts++;
            }
        }

        return [
            'registered',
            [
                'iterations' => $iterations,
                'variant' => $variant,
                'distinct_request_ids' => count($requestIds),
                'request_id' => array_key_first($requestIds),
                'outcomes' => $outcomes,
                'conflicts' => $conflicts,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claimPauseThenGuard(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $claim = app(NotificationDistributionClaimer::class)->claim(self::uuid($parameters, 'distribution_id'));

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', [], null];
        }

        $barrier->arriveAndWait(
            gate: self::string($parameters, 'pause_gate'),
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );

        $started = app(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim);

        return [
            $started ? 'execution_started' : 'execution_rejected',
            [
                'distribution_id' => $claim->distributionId,
                'attempt_id' => $claim->attemptId,
                'execution_started' => $started,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function maintenance(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        self::arriveAtOptionalGate($parameters, 'race_gate', $barrier, $workerId, $connectionId, $timeout);

        $limit = self::integer($parameters, 'limit', 1, 1000);
        self::useInMemoryDispatcher();
        $counts = app(NotificationMaintenanceService::class)->run($limit);

        return ['maintained', ['counts' => $counts], null];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function resolveUncertainCommand(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        if (isset($parameters['race_gate'])) {
            $barrier->arriveAndWait(
                gate: self::string($parameters, 'race_gate'),
                participant: $workerId,
                metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
                timeoutSeconds: $timeout,
            );
        }

        return self::runResolutionCommand($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function runResolutionCommand(array $parameters): array
    {
        $exitCode = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => self::uuid($parameters, 'distribution_id'),
            '--actor' => self::email($parameters, 'actor_email'),
            '--decision' => 'confirmed_succeeded',
            '--justification' => 'Concurrence de test : preuve synthétique contrôlée.',
            '--evidence-reference' => 'test:synthetic-evidence',
            '--force' => true,
            '--json' => true,
        ]);

        return [
            $exitCode === 0 ? 'resolved' : 'resolution_rejected',
            ['command_exit_code' => $exitCode],
            $exitCode === 0 ? null : 'resolution_rejected',
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function dispatchDue(array $parameters): array
    {
        $publishedJobs = 0;
        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')
            ->zeroOrMoreTimes()
            ->andReturnUsing(static function (mixed $job) use (&$publishedJobs): mixed {
                if (! $job instanceof SendNotificationDistribution) {
                    throw new RuntimeException('Le scheduler a soumis un job inattendu.');
                }

                $publishedJobs++;

                return $job;
            });
        app()->instance(Dispatcher::class, $dispatcher);

        $count = app(NotificationDistributionScheduler::class)
            ->dispatchDue(self::integer($parameters, 'limit', 1, 1000));

        return [
            'dispatch_checked',
            [
                'dispatched' => $count,
                'published_jobs' => $publishedJobs,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claimMarkPause(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $claim = self::claimAndMarkExecution($parameters);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', [], null];
        }

        $barrier->arriveAndWait(
            gate: self::string($parameters, 'pause_gate'),
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );

        return [
            'execution_started',
            [
                'distribution_id' => $claim->distributionId,
                'attempt_id' => $claim->attemptId,
                'attempt_number' => $claim->attemptNumber,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claimMarkPauseFinalize(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $claim = self::claimAndMarkExecution($parameters);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', [], null];
        }

        $barrier->arriveAndWait(
            gate: self::string($parameters, 'pause_gate'),
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );

        return self::finalizeStaleClaim($claim);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claimMarkPauseRace(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $claim = self::claimAndMarkExecution($parameters);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', [], null];
        }

        $barrier->arriveAndWait(
            gate: self::string($parameters, 'pause_gate'),
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );
        $barrier->arriveAndWait(
            gate: self::string($parameters, 'race_gate'),
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );

        return self::finalizeStaleClaim($claim);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function deadlockPair(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $firstId = self::uuid($parameters, 'first_distribution_id');
        $secondId = self::uuid($parameters, 'second_distribution_id');

        if ($firstId === $secondId) {
            throw new RuntimeException('Les deux lignes de deadlock doivent être distinctes.');
        }

        $order = self::string($parameters, 'lock_order');
        [$first, $second] = $order === 'forward'
            ? [$firstId, $secondId]
            : ($order === 'reverse' ? [$secondId, $firstId] : [null, null]);

        if (! is_string($first) || ! is_string($second)) {
            throw new RuntimeException('Ordre de verrouillage invalide.');
        }

        try {
            DB::transaction(function () use (
                $first,
                $second,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ): void {
                self::incrementLockedDistribution($first);

                $barrier->arriveAndWait(
                    gate: 'deadlock-locks-held',
                    participant: $workerId,
                    metadata: [
                        'pid' => getmypid(),
                        'connection_id' => $connectionId,
                        'locked_distribution_id' => $first,
                        'next_target_distribution_id' => $second,
                        'lock_mode' => 'for_update',
                    ],
                    timeoutSeconds: $timeout,
                );

                self::incrementLockedDistribution($second);
            });
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
            $primary = SqlErrorMetadata::primary($errors);
            $cause = $primary['cause'] ?? null;

            if ($cause !== SqlErrorMetadata::CATEGORY_DEADLOCK) {
                return [
                    'transaction_failed',
                    [
                        'database_error_code' => self::databaseError($exception),
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                    ],
                    'unexpected_transaction_error',
                ];
            }

            return [
                'deadlock_victim',
                [
                    'sql_state_or_vendor_code' => (string) ($primary['native_code'] ?? $primary['sqlstate']),
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                    'first_locked_distribution_id' => $first,
                    'second_requested_distribution_id' => $second,
                    'transaction_rolled_back' => DB::transactionLevel() === 0,
                ],
                null,
            ];
        }

        return [
            'transaction_committed',
            [
                'database_error_code' => null,
                'first_locked_distribution_id' => $first,
                'second_requested_distribution_id' => $second,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function maintenanceLockRace(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $attemptId = self::uuid($parameters, 'attempt_id');
        $lockOrder = self::string($parameters, 'lock_order');
        if (! in_array($lockOrder, ['distribution', 'attempt'], true)) {
            throw new RuntimeException('Ordre de verrouillage de maintenance invalide.');
        }

        try {
            $counts = DB::transaction(function () use (
                $distributionId,
                $attemptId,
                $lockOrder,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ): array {
                if ($lockOrder === 'distribution') {
                    DB::table('notification_distributions')
                        ->where('id', $distributionId)
                        ->lockForUpdate()
                        ->first();
                } else {
                    DB::table('notification_attempts')
                        ->where('id', $attemptId)
                        ->lockForUpdate()
                        ->first();
                }

                $barrier->arriveAndWait(
                    gate: 'maintenance-lock-race-locks-held',
                    participant: $workerId,
                    metadata: [
                        'pid' => getmypid(),
                        'connection_id' => $connectionId,
                        'locked_resource' => $lockOrder,
                        'locked_id' => $lockOrder === 'distribution' ? $distributionId : $attemptId,
                    ],
                    timeoutSeconds: $timeout,
                );

                return app(NotificationMaintenanceService::class)->run(10);
            });
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
            $primary = SqlErrorMetadata::primary($errors);

            return [
                'maintenance_aborted_during_lock_race',
                [
                    'transaction_rolled_back' => DB::transactionLevel() === 0,
                    'transaction_level_after' => DB::transactionLevel(),
                    'connection_usable_after' => self::connectionIsUsable(),
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                ],
                null,
            ];
        }

        return [
            'maintained',
            ['counts' => $counts],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function reservePausePublication(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')
            ->once()
            ->andReturnUsing(function (mixed $job) use (
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ): mixed {
                if (! $job instanceof SendNotificationDistribution) {
                    throw new RuntimeException('Le scheduler a soumis un job inattendu.');
                }

                $barrier->arriveAndWait(
                    gate: 'dispatch-publication-entered',
                    participant: $workerId,
                    metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
                    timeoutSeconds: $timeout,
                );

                return $job;
            });
        app()->instance(Dispatcher::class, $dispatcher);

        $scheduled = app(NotificationDistributionScheduler::class)
            ->schedulePlanned(self::uuid($parameters, 'distribution_id'));

        return ['scheduled', ['reservation_created' => $scheduled], null];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function finalizeWithProcessSqlFailure(array $parameters): array
    {
        $claim = self::claimAndMarkExecution($parameters);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', [], null];
        }

        $connectionName = DB::getDefaultConnection();
        $configurationKey = 'database.connections.'.$connectionName;
        $originalConfiguration = config($configurationKey);

        if (! is_array($originalConfiguration)) {
            throw new RuntimeException('Configuration SQL de test indisponible.');
        }

        config()->set($configurationKey.'.host', '127.0.0.1');
        config()->set($configurationKey.'.port', '1');
        DB::purge($connectionName);

        $finalizationFailed = false;

        try {
            app(NotificationDistributionFinalizer::class)->markSucceeded($claim, 'test:synthetic');
        } catch (Throwable) {
            $finalizationFailed = true;
        } finally {
            config()->set($configurationKey, $originalConfiguration);
            DB::purge($connectionName);
        }

        if (! $finalizationFailed) {
            return ['unexpected_success', ['connection_restored' => false], 'failure_injection_ineffective'];
        }

        try {
            $guard = SqlServerGuard::fromEnvironment();
            $identity = $guard->verifyPdo(DB::connection($connectionName)->getPdo());
        } catch (Throwable) {
            return ['connection_not_restored', ['connection_restored' => false], 'connection_restore_failed'];
        }

        return [
            'finalization_failed_connection_restored',
            [
                'connection_restored' => true,
                'engine' => $identity['engine'],
                'engine_version' => $identity['version'],
                'attempt_id' => $claim->attemptId,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function claimAndMarkExecution(array $parameters): ?NotificationDistributionClaim
    {
        $claim = app(NotificationDistributionClaimer::class)
            ->claim(self::uuid($parameters, 'distribution_id'));

        if (! $claim instanceof NotificationDistributionClaim) {
            return null;
        }

        if (! app(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim)) {
            return null;
        }

        return $claim;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function finalizeStaleClaim(NotificationDistributionClaim $claim): array
    {
        try {
            app(NotificationDistributionFinalizer::class)->markSucceeded($claim, 'test:synthetic');

            return ['finalized', ['distribution_id' => $claim->distributionId], null];
        } catch (Throwable) {
            $status = DB::table('notification_distributions')
                ->where('id', $claim->distributionId)
                ->value('status');
            $token = DB::table('notification_distributions')
                ->where('id', $claim->distributionId)
                ->value('claim_token');

            if ($status !== 'processing' || ! is_string($token) || ! hash_equals($token, $claim->claimToken)) {
                return ['fenced', ['distribution_status' => $status], null];
            }

            return ['finalization_failed', ['distribution_status' => $status], 'finalization_failed'];
        }
    }

    private static function incrementLockedDistribution(string $distributionId): void
    {
        $row = DB::table('notification_distributions')
            ->where('id', $distributionId)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            throw new RuntimeException('Ligne de distribution de deadlock absente.');
        }

        DB::table('notification_distributions')
            ->where('id', $distributionId)
            ->update(['dispatch_count' => DB::raw('dispatch_count + 1')]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function finalizeClaim(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $providerReference = self::string($parameters, 'provider_reference');
        $claim = self::loadClaimFromDatabase($distributionId);

        self::arriveAtOptionalGate($parameters, 'race_gate', $barrier, $workerId, $connectionId, $timeout);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_finalizable', ['distribution_id' => $distributionId], null];
        }

        try {
            app(NotificationDistributionFinalizer::class)->markSucceeded($claim, $providerReference);

            return [
                'finalized',
                [
                    'distribution_id' => $claim->distributionId,
                    'attempt_id' => $claim->attemptId,
                    'provider_reference' => $providerReference,
                ],
                null,
            ];
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
            $primary = SqlErrorMetadata::primary($errors);

            if ($primary !== null) {
                return [
                    'finalization_sql_error',
                    [
                        'distribution_id' => $claim->distributionId,
                        'attempt_id' => $claim->attemptId,
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                    ],
                    'finalization_sql_error',
                ];
            }

            $row = DB::table('notification_distributions')->where('id', $distributionId)->first();

            return [
                'fenced',
                [
                    'distribution_id' => $distributionId,
                    'attempt_id' => $claim->attemptId,
                    'distribution_status' => is_object($row) ? ($row->status ?? null) : null,
                ],
                null,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function resolveUncertain(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        self::arriveAtOptionalGate($parameters, 'race_gate', $barrier, $workerId, $connectionId, $timeout);

        $distributionId = self::uuid($parameters, 'distribution_id');
        $resolution = self::resolutionFromParameters($parameters);

        try {
            app(NotificationReconciliationService::class)->resolveUncertain($distributionId, $resolution);

            return [
                'resolved',
                [
                    'distribution_id' => $distributionId,
                    'decision' => $resolution->decision->value,
                ],
                null,
            ];
        } catch (NotificationReconciliationException $exception) {
            return [
                'rejected',
                [
                    'distribution_id' => $distributionId,
                    'decision' => $resolution->decision->value,
                    'rejection_code' => self::reconciliationExceptionCode($exception),
                ],
                null,
            ];
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
            $primary = SqlErrorMetadata::primary($errors);

            if ($primary !== null) {
                return [
                    'resolution_sql_error',
                    [
                        'distribution_id' => $distributionId,
                        'decision' => $resolution->decision->value,
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                    ],
                    'resolution_sql_error',
                ];
            }

            return [
                'resolution_failed',
                [
                    'distribution_id' => $distributionId,
                    'decision' => $resolution->decision->value,
                ],
                'resolution_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function reconcileStale(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        self::arriveAtOptionalGate($parameters, 'race_gate', $barrier, $workerId, $connectionId, $timeout);

        $limit = self::integer($parameters, 'limit', 1, 1000);
        $reconciled = app(NotificationReconciliationService::class)->reconcileStaleProcessing($limit);

        return ['reconciled', ['reconciled' => $reconciled], null];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function uniqueInsertRace(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $sharedProducer = self::string($parameters, 'shared_producer');
        $sharedHash = self::string($parameters, 'shared_hash');
        $markerProducer = self::string($parameters, 'marker_producer');
        $markerHash = self::string($parameters, 'marker_hash');

        if (preg_match('/^[a-f0-9]{64}$/D', $sharedHash) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $markerHash) !== 1) {
            throw new RuntimeException('Empreinte de contrainte unique invalide.');
        }

        $markerId = (string) Str::uuid();
        $targetId = (string) Str::uuid();

        try {
            DB::transaction(function () use (
                $markerId,
                $markerProducer,
                $markerHash,
                $targetId,
                $sharedProducer,
                $sharedHash,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ): void {
                self::insertProbeRequest($markerId, $markerProducer, $markerHash);
                $barrier->arriveAndWait(
                    gate: 'unique-insert-ready',
                    participant: $workerId,
                    metadata: [
                        'pid' => getmypid(),
                        'connection_id' => $connectionId,
                        'marker_id' => $markerId,
                    ],
                    timeoutSeconds: $timeout,
                );
                self::insertProbeRequest($targetId, $sharedProducer, $sharedHash);
            });

            return ['committed', ['marker_id' => $markerId, 'target_id' => $targetId], null];
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
            $primary = SqlErrorMetadata::primary($errors);

            if (($primary['category'] ?? null) === SqlErrorMetadata::CATEGORY_UNIQUE_CONSTRAINT_VIOLATION) {
                $markerPersisted = DB::table('notification_requests')->where('id', $markerId)->exists();

                return [
                    'conflict',
                    [
                        'marker_id' => $markerId,
                        'target_id' => $targetId,
                        'marker_persisted' => $markerPersisted,
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                    ],
                    null,
                ];
            }

            return [
                'insert_failed',
                [
                    'marker_id' => $markerId,
                    'target_id' => $targetId,
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                ],
                'insert_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claimThenSqlFailure(array $parameters): array
    {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $claim = null;

        DB::beginTransaction();

        try {
            $claim = app(NotificationDistributionClaimer::class)->claim($distributionId);

            if (! $claim instanceof NotificationDistributionClaim) {
                DB::rollBack();

                return ['not_claimed', ['distribution_id' => $distributionId], null];
            }

            $intermediateDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->first();
            $intermediateAttempt = DB::table('notification_attempts')
                ->where('id', $claim->attemptId)
                ->first();

            $errors = [];
            $primary = null;

            try {
                self::insertInvalidAttempt();
            } catch (Throwable $exception) {
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
            }

            DB::rollBack();

            if ($primary === null) {
                return [
                    'unexpected_error_not_raised',
                    ['distribution_id' => $distributionId],
                    'unexpected_error_not_raised',
                ];
            }

            $afterDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->first();
            $afterAttempts = DB::table('notification_attempts')
                ->where('distribution_id', $distributionId)
                ->count();

            return [
                'rolled_back',
                [
                    'distribution_id' => $distributionId,
                    'claimed_attempt_id' => $claim->attemptId,
                    'intermediate_distribution_status' => is_object($intermediateDistribution)
                        ? ($intermediateDistribution->status ?? null)
                        : null,
                    'intermediate_attempt_count' => (int) ($intermediateDistribution->attempt_count ?? 0),
                    'intermediate_attempt_present' => $intermediateAttempt !== null,
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                    'after_status' => is_object($afterDistribution) ? ($afterDistribution->status ?? null) : null,
                    'after_attempt_count' => (int) ($afterDistribution->attempt_count ?? 0),
                    'after_attempts' => $afterAttempts,
                    'transaction_level' => DB::transactionLevel(),
                ],
                null,
            ];
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                self::rollBackOuterQuietly();
            }

            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());

            return [
                'claim_failure_setup_failed',
                ['sql_error' => SqlErrorMetadata::primary($errors), 'sql_errors' => $errors],
                'claim_failure_setup_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function finalizeThenDistributionUpdateFailure(array $parameters): array
    {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $claim = self::loadClaimFromDatabase($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_finalizable', ['distribution_id' => $distributionId], null];
        }

        DB::beginTransaction();

        try {
            app(NotificationDistributionFinalizer::class)->markSucceeded(
                $claim,
                'test:intermediate-before-failure',
            );

            $intermediateDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->first();
            $intermediateAttempt = DB::table('notification_attempts')
                ->where('id', $claim->attemptId)
                ->first();

            $errors = [];
            $primary = null;

            try {
                DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->update(['channel' => str_repeat('x', 64)]);
            } catch (Throwable $exception) {
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
            }

            if ($primary === null) {
                DB::rollBack();

                return [
                    'unexpected_update_succeeded',
                    ['distribution_id' => $distributionId],
                    'unexpected_update_succeeded',
                ];
            }

            DB::rollBack();

            $afterDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->first();
            $afterAttempt = DB::table('notification_attempts')
                ->where('id', $claim->attemptId)
                ->first();
            $afterClaimToken = is_object($afterDistribution) ? ($afterDistribution->claim_token ?? null) : null;

            return [
                'rolled_back',
                [
                    'distribution_id' => $distributionId,
                    'attempt_id' => $claim->attemptId,
                    'intermediate_distribution_status' => is_object($intermediateDistribution)
                        ? ($intermediateDistribution->status ?? null)
                        : null,
                    'intermediate_attempt_status' => is_object($intermediateAttempt)
                        ? ($intermediateAttempt->status ?? null)
                        : null,
                    'intermediate_attempt_result' => is_object($intermediateAttempt)
                        ? ($intermediateAttempt->result ?? null)
                        : null,
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                    'after_distribution_status' => is_object($afterDistribution)
                        ? ($afterDistribution->status ?? null)
                        : null,
                    'after_attempt_status' => is_object($afterAttempt) ? ($afterAttempt->status ?? null) : null,
                    'after_attempt_result' => is_object($afterAttempt) ? ($afterAttempt->result ?? null) : null,
                    'after_claim_restored' => is_string($afterClaimToken)
                        && hash_equals($claim->claimToken, $afterClaimToken),
                    'after_processed_at_present' => is_object($afterDistribution)
                        && ($afterDistribution->processed_at ?? null) !== null,
                    'after_completed_at_present' => is_object($afterAttempt)
                        && ($afterAttempt->completed_at ?? null) !== null,
                    'after_provider_reference_present' => is_object($afterAttempt)
                        && ($afterAttempt->provider_reference ?? null) !== null,
                    'transaction_level' => DB::transactionLevel(),
                ],
                null,
            ];
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                self::rollBackOuterQuietly();
            }

            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());

            return [
                'finalization_failure_setup_failed',
                ['sql_error' => SqlErrorMetadata::primary($errors), 'sql_errors' => $errors],
                'finalization_failure_setup_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claimDeadlock(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $role = self::string($parameters, 'role');
        $distributionId = self::uuid($parameters, 'distribution_id');

        if ($role === 'blocker') {
            $anchors = self::uuidList($parameters, 'anchor_distribution_ids', 1, 20);
            DB::beginTransaction();

            try {
                $gapRow = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->where('attempt_number', 1)
                    ->lockForUpdate()
                    ->first();

                if ($gapRow !== null) {
                    DB::rollBack();

                    return ['blocker_setup_failed', ['reason' => 'attempt_exists'], 'blocker_setup_failed'];
                }

                foreach ($anchors as $anchorId) {
                    $updated = DB::table('notification_distributions')
                        ->where('id', $anchorId)
                        ->update([
                            'dispatch_count' => DB::raw('dispatch_count + 1'),
                            'updated_at' => now(),
                        ]);

                    if ($updated !== 1) {
                        throw new RuntimeException('Ancre de deadlock absente.');
                    }
                }

                $barrier->arriveAndWait(
                    gate: 'claim-deadlock-blocker-locked',
                    participant: $workerId,
                    metadata: [
                        'pid' => getmypid(),
                        'connection_id' => $connectionId,
                        'gap_locked_distribution_id' => $distributionId,
                        'next_target_distribution_id' => $distributionId,
                        'lock_mode' => 'for_update_gap',
                    ],
                    timeoutSeconds: $timeout,
                );

                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->lockForUpdate()
                    ->first();

                if ($distribution === null) {
                    throw new RuntimeException('Distribution de deadlock absente.');
                }

                DB::commit();

                return [
                    'blocker_committed',
                    [
                        'distribution_id' => $distributionId,
                        'anchors_updated' => count($anchors),
                        'distribution_locked_after_release' => true,
                    ],
                    null,
                ];
            } catch (Throwable $exception) {
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
                self::rollBackOuterQuietly();

                if (($primary['category'] ?? null) === SqlErrorMetadata::CATEGORY_DEADLOCK) {
                    return [
                        'blocker_deadlock_victim',
                        [
                            'sql_error' => $primary,
                            'sql_errors' => $errors,
                            'transaction_level' => DB::transactionLevel(),
                        ],
                        null,
                    ];
                }

                return [
                    'blocker_failed',
                    [
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                        'transaction_level' => DB::transactionLevel(),
                    ],
                    'blocker_failed',
                ];
            }
        }

        if ($role !== 'claim') {
            throw new RuntimeException('Rôle de deadlock de claim invalide.');
        }

        $recoveryDistributionId = self::uuid($parameters, 'recovery_distribution_id');
        DB::beginTransaction();

        try {
            $lockedDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->lockForUpdate()
                ->first();

            if ($lockedDistribution === null) {
                throw new RuntimeException('Distribution de claim absente.');
            }

            $barrier->arriveAndWait(
                gate: 'claim-deadlock-claim-locked',
                participant: $workerId,
                metadata: [
                    'pid' => getmypid(),
                    'connection_id' => $connectionId,
                    'locked_distribution_id' => $distributionId,
                    'lock_mode' => 'for_update',
                ],
                timeoutSeconds: $timeout,
            );

            try {
                $claim = app(NotificationDistributionClaimer::class)->claim($distributionId);
                $levelBeforeCommit = DB::transactionLevel();

                if ($levelBeforeCommit > 0) {
                    DB::commit();
                }

                return [
                    'claim_committed',
                    [
                        'distribution_id' => $distributionId,
                        'claimed' => $claim instanceof NotificationDistributionClaim,
                        'attempt_id' => $claim instanceof NotificationDistributionClaim ? $claim->attemptId : null,
                        'transaction_level' => $levelBeforeCommit,
                    ],
                    null,
                ];
            } catch (Throwable $exception) {
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
                self::rollBackOuterQuietly();

                if (($primary['category'] ?? null) === SqlErrorMetadata::CATEGORY_DEADLOCK) {
                    $afterDistribution = DB::table('notification_distributions')
                        ->where('id', $distributionId)
                        ->first();
                    $afterAttempts = DB::table('notification_attempts')
                        ->where('distribution_id', $distributionId)
                        ->count();
                    $recoveryClaim = app(NotificationDistributionClaimer::class)->claim($recoveryDistributionId);

                    return [
                        'claim_deadlock_rolled_back',
                        [
                            'distribution_id' => $distributionId,
                            'sql_error' => $primary,
                            'sql_errors' => $errors,
                            'after_status' => is_object($afterDistribution)
                                ? ($afterDistribution->status ?? null)
                                : null,
                            'after_attempt_count' => (int) ($afterDistribution->attempt_count ?? 0),
                            'after_claim_token_present' => is_object($afterDistribution)
                                && ($afterDistribution->claim_token ?? null) !== null,
                            'after_attempts' => $afterAttempts,
                            'transaction_level' => DB::transactionLevel(),
                            'recovery_distribution_id' => $recoveryDistributionId,
                            'recovery_claimed' => $recoveryClaim instanceof NotificationDistributionClaim,
                            'recovery_attempt_id' => $recoveryClaim instanceof NotificationDistributionClaim
                                ? $recoveryClaim->attemptId
                                : null,
                        ],
                        null,
                    ];
                }

                return [
                    'claim_failed',
                    [
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                        'transaction_level' => DB::transactionLevel(),
                    ],
                    'claim_failed',
                ];
            }
        } catch (Throwable $exception) {
            self::rollBackOuterQuietly();
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());

            return [
                'claim_worker_failed',
                [
                    'sql_error' => SqlErrorMetadata::primary($errors),
                    'sql_errors' => $errors,
                    'transaction_level' => DB::transactionLevel(),
                ],
                'claim_worker_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function resolutionDeadlock(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $resolution = self::resolutionFromParameters($parameters);
        DB::beginTransaction();

        try {
            $lockedDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->lockForUpdate()
                ->first();

            if ($lockedDistribution === null) {
                throw new RuntimeException('Distribution de réconciliation absente.');
            }

            $barrier->arriveAndWait(
                gate: 'resolution-deadlock-distribution-locked',
                participant: $workerId,
                metadata: [
                    'pid' => getmypid(),
                    'connection_id' => $connectionId,
                    'locked_distribution_id' => $distributionId,
                    'lock_mode' => 'for_update',
                ],
                timeoutSeconds: $timeout,
            );

            try {
                app(NotificationReconciliationService::class)->resolveUncertain($distributionId, $resolution);
                $levelBeforeCommit = DB::transactionLevel();

                if ($levelBeforeCommit > 0) {
                    DB::commit();
                }

                return [
                    'resolution_committed',
                    [
                        'distribution_id' => $distributionId,
                        'decision' => $resolution->decision->value,
                    ],
                    null,
                ];
            } catch (Throwable $exception) {
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
                self::rollBackOuterQuietly();

                if (($primary['category'] ?? null) === SqlErrorMetadata::CATEGORY_DEADLOCK) {
                    $afterDistribution = DB::table('notification_distributions')
                        ->where('id', $distributionId)
                        ->first();
                    $reconciliation = DB::table('notification_reconciliations')
                        ->where('distribution_id', $distributionId)
                        ->orderBy('id')
                        ->first();

                    return [
                        'resolution_deadlock_rolled_back',
                        [
                            'distribution_id' => $distributionId,
                            'decision' => $resolution->decision->value,
                            'sql_error' => $primary,
                            'sql_errors' => $errors,
                            'after_distribution_status' => is_object($afterDistribution)
                                ? ($afterDistribution->status ?? null)
                                : null,
                            'after_distribution_attempt_count' => (int) ($afterDistribution->attempt_count ?? 0),
                            'after_reconciliation_count' => DB::table('notification_reconciliations')
                                ->where('distribution_id', $distributionId)
                                ->count(),
                            'after_reconciliation_decision' => is_object($reconciliation)
                                ? ($reconciliation->decision ?? null)
                                : null,
                            'after_reconciliation_after_status' => is_object($reconciliation)
                                ? ($reconciliation->after_status ?? null)
                                : null,
                            'after_reconciliation_resolved_at_present' => is_object($reconciliation)
                                && ($reconciliation->resolved_at ?? null) !== null,
                            'transaction_level' => DB::transactionLevel(),
                        ],
                        null,
                    ];
                }

                return [
                    'resolution_deadlock_failed',
                    [
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                        'transaction_level' => DB::transactionLevel(),
                    ],
                    'resolution_deadlock_failed',
                ];
            }
        } catch (Throwable $exception) {
            self::rollBackOuterQuietly();
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());

            return [
                'resolution_deadlock_worker_failed',
                [
                    'sql_error' => SqlErrorMetadata::primary($errors),
                    'sql_errors' => $errors,
                    'transaction_level' => DB::transactionLevel(),
                ],
                'resolution_deadlock_worker_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function reconciliationLockBlocker(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $reconciliationId = self::uuid($parameters, 'reconciliation_id');
        $anchors = self::uuidList($parameters, 'anchor_distribution_ids', 1, 20);
        DB::beginTransaction();

        try {
            $reconciliation = DB::table('notification_reconciliations')
                ->where('id', $reconciliationId)
                ->lockForUpdate()
                ->first();

            if ($reconciliation === null) {
                throw new RuntimeException('Réconciliation de deadlock absente.');
            }

            foreach ($anchors as $anchorId) {
                $updated = DB::table('notification_distributions')
                    ->where('id', $anchorId)
                    ->update([
                        'dispatch_count' => DB::raw('dispatch_count + 1'),
                        'updated_at' => now(),
                    ]);

                if ($updated !== 1) {
                    throw new RuntimeException('Ancre de deadlock absente.');
                }
            }

            $barrier->arriveAndWait(
                gate: 'resolution-deadlock-reconciliation-locked',
                participant: $workerId,
                metadata: [
                    'pid' => getmypid(),
                    'connection_id' => $connectionId,
                    'locked_reconciliation_id' => $reconciliationId,
                    'next_target_distribution_id' => $distributionId,
                    'lock_mode' => 'for_update',
                ],
                timeoutSeconds: $timeout,
            );

            $distribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->lockForUpdate()
                ->first();

            if ($distribution === null) {
                throw new RuntimeException('Distribution de deadlock absente.');
            }

            DB::commit();

            return [
                'blocker_committed',
                [
                    'distribution_id' => $distributionId,
                    'reconciliation_id' => $reconciliationId,
                    'anchors_updated' => count($anchors),
                ],
                null,
            ];
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
            $primary = SqlErrorMetadata::primary($errors);
            self::rollBackOuterQuietly();

            if (($primary['category'] ?? null) === SqlErrorMetadata::CATEGORY_DEADLOCK) {
                return [
                    'blocker_deadlock_victim',
                    [
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                        'transaction_level' => DB::transactionLevel(),
                    ],
                    null,
                ];
            }

            return [
                'blocker_failed',
                [
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                    'transaction_level' => DB::transactionLevel(),
                ],
                'blocker_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function connectionLossTransaction(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $recoveryDistributionId = self::uuid($parameters, 'recovery_distribution_id');
        $uncommittedCount = null;
        $operationStartedAt = hrtime(true);
        $timings = [];

        try {
            DB::transaction(function () use (
                $distributionId,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
                &$uncommittedCount,
            ): void {
                DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->update([
                        'dispatch_count' => DB::raw('dispatch_count + 1'),
                        'updated_at' => now(),
                    ]);
                $uncommittedCount = (int) DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->value('dispatch_count');
                $metadata = [
                    'pid' => getmypid(),
                    'connection_id' => $connectionId,
                    'distribution_id' => $distributionId,
                    'uncommitted_dispatch_count' => $uncommittedCount,
                ];
                $barrier->arriveAndWait(
                    gate: 'connection-loss-transaction-staged',
                    participant: $workerId,
                    metadata: $metadata,
                    timeoutSeconds: $timeout,
                );
            });

            return [
                'unexpected_commit_success',
                ['connection_id' => $connectionId],
                'unexpected_commit_success',
            ];
        } catch (Throwable $exception) {
            $timings['commit_failed_at_ms'] = round((hrtime(true) - $operationStartedAt) / 1_000_000, 3);
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot(), 'commit');
            $primary = SqlErrorMetadata::primary($errors);
            $transactionLevelAfter = DB::transactionLevel();

            if (
                ($primary['category'] ?? null) !== SqlErrorMetadata::CATEGORY_ERROR_DURING_COMMIT
                || ($primary['cause'] ?? null) !== SqlErrorMetadata::CATEGORY_CONNECTION_LOST
            ) {
                return [
                    'unexpected_transaction_error',
                    [
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                        'transaction_level_after' => $transactionLevelAfter,
                    ],
                    'unexpected_transaction_error',
                ];
            }

            try {
                $reconnectedConnectionId = self::currentConnectionId();
                $timings['reconnected_at_ms'] = round((hrtime(true) - $operationStartedAt) / 1_000_000, 3);
                $databaseRow = DB::selectOne('SELECT DATABASE() AS database_name');
                $originalAfterReconnect = (int) DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->value('dispatch_count');
                DB::transaction(function () use ($recoveryDistributionId): void {
                    DB::table('notification_distributions')
                        ->where('id', $recoveryDistributionId)
                        ->update([
                            'dispatch_count' => DB::raw('dispatch_count + 1'),
                            'updated_at' => now(),
                        ]);
                });
                $recoveryApplied = (int) DB::table('notification_distributions')
                    ->where('id', $recoveryDistributionId)
                    ->value('dispatch_count') === 1;
                $timings['recovery_done_at_ms'] = round((hrtime(true) - $operationStartedAt) / 1_000_000, 3);

                return [
                    'connection_lost_during_commit',
                    [
                        'distribution_id' => $distributionId,
                        'recovery_distribution_id' => $recoveryDistributionId,
                        'initial_connection_id' => $connectionId,
                        'uncommitted_dispatch_count' => $uncommittedCount,
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                        'transaction_level_after' => $transactionLevelAfter,
                        'commit_acknowledged' => false,
                        'commit_outcome' => 'server_rolled_back_uncommitted_transaction',
                        'commit_outcome_verified_by_sql' => true,
                        'original_dispatch_count_after_reconnect' => $originalAfterReconnect,
                        'reconnected_connection_id' => $reconnectedConnectionId,
                        'connection_restored' => $reconnectedConnectionId > 0
                            && $reconnectedConnectionId !== $connectionId,
                        'recovery_applied' => $recoveryApplied,
                        'database_restored' => is_object($databaseRow)
                            && ($databaseRow->database_name ?? null) === 'rh_c2me_test',
                        'timings_ms' => $timings,
                    ],
                    null,
                ];
            } catch (Throwable $reconnectException) {
                $reconnectErrors = SqlErrorMetadata::resolve($reconnectException, SqlStatementProbe::snapshot());

                return [
                    'reconnection_failed',
                    [
                        'sql_error' => $primary,
                        'sql_errors' => array_merge($errors, $reconnectErrors),
                        'transaction_level_after' => $transactionLevelAfter,
                    ],
                    'reconnection_failed',
                ];
            }
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function connectionWitness(
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $before = self::currentConnectionId();
        $barrier->arriveAndWait(
            gate: 'connection-witness-ready',
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );
        $after = self::currentConnectionId();

        return [
            'connection_alive',
            [
                'connection_id_before' => $before,
                'connection_id_after' => $after,
                'same_connection' => $before === $after && $after === $connectionId,
                'connection_usable' => self::connectionIsUsable(),
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function lockHolder(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');

        try {
            DB::transaction(function () use (
                $distributionId,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ): void {
                $row = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new RuntimeException('Distribution à verrouiller absente.');
                }

                $metadata = [
                    'pid' => getmypid(),
                    'connection_id' => $connectionId,
                    'locked_distribution_id' => $distributionId,
                    'lock_mode' => 'for_update',
                ];
                $barrier->arriveAndWait(
                    gate: 'lock-held',
                    participant: $workerId,
                    metadata: $metadata,
                    timeoutSeconds: $timeout,
                );
                $barrier->arriveAndWait(
                    gate: 'hold-until-victim-done',
                    participant: $workerId,
                    metadata: $metadata,
                    timeoutSeconds: $timeout,
                );
            });

            return [
                'lock_released',
                [
                    'distribution_id' => $distributionId,
                    'transaction_level' => DB::transactionLevel(),
                ],
                null,
            ];
        } catch (Throwable $exception) {
            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());

            return [
                'lock_holder_failed',
                ['sql_error' => SqlErrorMetadata::primary($errors), 'sql_errors' => $errors],
                'lock_holder_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function lockTimeoutVictim(array $parameters, int $connectionId): array
    {
        $lockedDistributionId = self::uuid($parameters, 'locked_distribution_id');
        $anchorDistributionId = self::uuid($parameters, 'anchor_distribution_id');
        $recoveryDistributionId = self::uuid($parameters, 'recovery_distribution_id');
        $timeoutSeconds = self::integer($parameters, 'wait_timeout_seconds', 1, 5);
        $originalTimeout = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS timeout_value')->timeout_value;
        $anchorBefore = (int) DB::table('notification_distributions')
            ->where('id', $anchorDistributionId)
            ->value('dispatch_count');
        $recoveryBefore = (int) DB::table('notification_distributions')
            ->where('id', $recoveryDistributionId)
            ->value('dispatch_count');
        $errors = [];
        $primary = null;
        $elapsedMilliseconds = 0.0;
        $unexpectedLock = false;
        $timeoutRestored = false;

        DB::statement('SET SESSION innodb_lock_wait_timeout = '.$timeoutSeconds);
        $startedAt = hrtime(true);

        try {
            try {
                DB::transaction(function () use (
                    $anchorDistributionId,
                    $lockedDistributionId,
                ): void {
                    DB::table('notification_distributions')
                        ->where('id', $anchorDistributionId)
                        ->update([
                            'dispatch_count' => DB::raw('dispatch_count + 1'),
                            'updated_at' => now(),
                        ]);
                    $row = DB::table('notification_distributions')
                        ->where('id', $lockedDistributionId)
                        ->lockForUpdate()
                        ->first();

                    if ($row === null) {
                        throw new RuntimeException('Distribution verrouillée absente.');
                    }
                });
                $unexpectedLock = true;
            } catch (Throwable $exception) {
                $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
            }
        } finally {
            try {
                if ($originalTimeout >= 1) {
                    DB::statement('SET SESSION innodb_lock_wait_timeout = '.$originalTimeout);
                    $timeoutRestored = (int) DB::selectOne(
                        'SELECT @@SESSION.innodb_lock_wait_timeout AS timeout_value',
                    )->timeout_value === $originalTimeout;
                }
            } catch (Throwable) {
                $timeoutRestored = false;
            }
        }

        if ($unexpectedLock) {
            return [
                'unexpected_lock_acquired',
                ['locked_distribution_id' => $lockedDistributionId],
                'unexpected_lock_acquired',
            ];
        }

        if (($primary['category'] ?? null) !== SqlErrorMetadata::CATEGORY_LOCK_WAIT_TIMEOUT) {
            return [
                'unexpected_timeout_error',
                [
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                    'transaction_level_after' => DB::transactionLevel(),
                ],
                'unexpected_timeout_error',
            ];
        }

        $transactionLevelAfter = DB::transactionLevel();
        $anchorAfterRollback = (int) DB::table('notification_distributions')
            ->where('id', $anchorDistributionId)
            ->value('dispatch_count');
        $connectionAfter = self::currentConnectionId();

        DB::transaction(function () use ($recoveryDistributionId): void {
            DB::table('notification_distributions')
                ->where('id', $recoveryDistributionId)
                ->update([
                    'dispatch_count' => DB::raw('dispatch_count + 1'),
                    'updated_at' => now(),
                ]);
        });

        $recoveryAfter = (int) DB::table('notification_distributions')
            ->where('id', $recoveryDistributionId)
            ->value('dispatch_count');

        return [
            'lock_wait_timeout',
            [
                'locked_distribution_id' => $lockedDistributionId,
                'anchor_distribution_id' => $anchorDistributionId,
                'recovery_distribution_id' => $recoveryDistributionId,
                'timeout_seconds' => $timeoutSeconds,
                'timeout_restored' => $timeoutRestored,
                'elapsed_ms' => round($elapsedMilliseconds, 3),
                'sql_error' => $primary,
                'sql_errors' => $errors,
                'transaction_level_after' => $transactionLevelAfter,
                'anchor_before' => $anchorBefore,
                'anchor_after_rollback' => $anchorAfterRollback,
                'connection_id_before' => $connectionId,
                'connection_id_after' => $connectionAfter,
                'connection_same' => $connectionId === $connectionAfter,
                'recovery_before' => $recoveryBefore,
                'recovery_after' => $recoveryAfter,
                'new_transaction_succeeded' => $recoveryAfter === $recoveryBefore + 1,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function rollbackThenReclaim(array $parameters, int $connectionId): array
    {
        $distributionId = self::uuid($parameters, 'distribution_id');
        DB::beginTransaction();

        try {
            $firstClaim = app(NotificationDistributionClaimer::class)->claim($distributionId);

            if (! $firstClaim instanceof NotificationDistributionClaim) {
                DB::rollBack();

                return ['not_claimed', ['distribution_id' => $distributionId], null];
            }

            $errors = [];
            $primary = null;

            try {
                self::insertInvalidAttempt();
            } catch (Throwable $exception) {
                $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());
                $primary = SqlErrorMetadata::primary($errors);
            }

            DB::rollBack();
            $transactionLevelAfterRollback = DB::transactionLevel();

            if ($primary === null) {
                return [
                    'unexpected_error_not_raised',
                    ['distribution_id' => $distributionId],
                    'unexpected_error_not_raised',
                ];
            }

            $afterRollbackDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->first();
            $afterRollbackAttempts = DB::table('notification_attempts')
                ->where('distribution_id', $distributionId)
                ->count();
            $recoveryClaim = app(NotificationDistributionClaimer::class)->claim($distributionId);

            if (! $recoveryClaim instanceof NotificationDistributionClaim) {
                return [
                    'reclaim_failed',
                    [
                        'distribution_id' => $distributionId,
                        'sql_error' => $primary,
                        'sql_errors' => $errors,
                    ],
                    'reclaim_failed',
                ];
            }

            $finalDistribution = DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->first();
            $finalAttempts = DB::table('notification_attempts')
                ->where('distribution_id', $distributionId)
                ->count();
            $newAttemptPresent = DB::table('notification_attempts')
                ->where('id', $recoveryClaim->attemptId)
                ->exists();
            $oldAttemptPresent = DB::table('notification_attempts')
                ->where('id', $firstClaim->attemptId)
                ->exists();
            $connectionAfter = self::currentConnectionId();

            return [
                'rolled_back_and_reclaimed',
                [
                    'distribution_id' => $distributionId,
                    'sql_error' => $primary,
                    'sql_errors' => $errors,
                    'old_attempt_id' => $firstClaim->attemptId,
                    'new_attempt_id' => $recoveryClaim->attemptId,
                    'new_attempt_number' => $recoveryClaim->attemptNumber,
                    'old_attempt_present_after_recovery' => $oldAttemptPresent,
                    'new_attempt_present' => $newAttemptPresent,
                    'token_rotated' => ! hash_equals($firstClaim->claimToken, $recoveryClaim->claimToken),
                    'after_rollback_status' => is_object($afterRollbackDistribution)
                        ? ($afterRollbackDistribution->status ?? null)
                        : null,
                    'after_rollback_attempt_count' => (int) ($afterRollbackDistribution->attempt_count ?? 0),
                    'after_rollback_attempts' => $afterRollbackAttempts,
                    'transaction_level_after_rollback' => $transactionLevelAfterRollback,
                    'final_status' => is_object($finalDistribution)
                        ? ($finalDistribution->status ?? null)
                        : null,
                    'final_attempt_count' => (int) ($finalDistribution->attempt_count ?? 0),
                    'final_attempts' => $finalAttempts,
                    'connection_id_before' => $connectionId,
                    'connection_id_after' => $connectionAfter,
                    'connection_same' => $connectionId === $connectionAfter,
                    'connection_usable' => self::connectionIsUsable(),
                ],
                null,
            ];
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                self::rollBackOuterQuietly();
            }

            $errors = SqlErrorMetadata::resolve($exception, SqlStatementProbe::snapshot());

            return [
                'reclaim_worker_failed',
                ['sql_error' => SqlErrorMetadata::primary($errors), 'sql_errors' => $errors],
                'reclaim_worker_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function loadClaimFromDatabase(string $distributionId): ?NotificationDistributionClaim
    {
        $distribution = DB::table('notification_distributions')->where('id', $distributionId)->first();

        if (
            ! is_object($distribution)
            || ($distribution->status ?? null) !== 'processing'
            || ! is_string($distribution->claim_token ?? null)
        ) {
            return null;
        }

        $attemptNumber = (int) ($distribution->attempt_count ?? 0);
        $attempt = DB::table('notification_attempts')
            ->where('distribution_id', $distributionId)
            ->where('attempt_number', $attemptNumber)
            ->first();

        if (
            ! is_object($attempt)
            || ($attempt->status ?? null) !== 'processing'
            || ($attempt->result ?? null) !== null
            || ! is_string($attempt->claim_token ?? null)
            || ! hash_equals($distribution->claim_token, $attempt->claim_token)
        ) {
            return null;
        }

        $channel = NotificationChannel::tryFrom((string) ($distribution->channel ?? ''));

        if (! $channel instanceof NotificationChannel) {
            return null;
        }

        try {
            $createdAt = new DateTimeImmutable((string) ($distribution->created_at ?? ''));
        } catch (Throwable) {
            return null;
        }

        return new NotificationDistributionClaim(
            distributionId: $distributionId,
            notificationRequestId: (string) ($distribution->notification_request_id ?? ''),
            channel: $channel,
            attemptId: (string) ($attempt->id ?? ''),
            attemptNumber: $attemptNumber,
            claimToken: $distribution->claim_token,
            distributionCreatedAt: $createdAt,
        );
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function resolutionFromParameters(array $parameters): NotificationReconciliationResolution
    {
        $decision = NotificationReconciliationDecision::tryFrom(self::string($parameters, 'decision'));

        if (
            ! $decision instanceof NotificationReconciliationDecision
            || $decision === NotificationReconciliationDecision::Unresolved
        ) {
            throw new RuntimeException('Décision de réconciliation invalide.');
        }

        $quiescenceReference = isset($parameters['worker_quiescence_reference'])
            ? self::string($parameters, 'worker_quiescence_reference')
            : null;
        $quiescenceConfirmedAt = isset($parameters['worker_quiescence_confirmed_at'])
            ? new DateTimeImmutable(self::string($parameters, 'worker_quiescence_confirmed_at'))
            : null;

        return new NotificationReconciliationResolution(
            decision: $decision,
            actorType: self::string($parameters, 'actor_type'),
            actorId: self::string($parameters, 'actor_id'),
            justification: self::string($parameters, 'justification'),
            evidenceReference: self::string($parameters, 'evidence_reference'),
            workerQuiescenceReference: $quiescenceReference,
            workerQuiescenceConfirmedAt: $quiescenceConfirmedAt,
        );
    }

    private static function reconciliationExceptionCode(NotificationReconciliationException $exception): string
    {
        return match ($exception->getMessage()) {
            NotificationReconciliationException::invalidResolution()->getMessage() => 'invalid_resolution',
            NotificationReconciliationException::distributionNotPending()->getMessage() => 'distribution_not_pending',
            NotificationReconciliationException::attemptNotReconcilable()->getMessage() => 'attempt_not_reconcilable',
            NotificationReconciliationException::retryNotAllowed()->getMessage() => 'retry_not_allowed',
            NotificationReconciliationException::distributionChanged()->getMessage() => 'distribution_changed',
            default => 'reconciliation_rejected',
        };
    }

    private static function insertProbeRequest(string $id, string $producer, string $idempotencyKeyHash): void
    {
        $now = now()->format('Y-m-d H:i:s');

        DB::table('notification_requests')->insert([
            'id' => $id,
            'producer' => $producer,
            'idempotency_key_hash' => $idempotencyKeyHash,
            'fingerprint' => hash('sha256', 'synthetic-fingerprint-'.$id),
            'key_id' => hash('sha256', 'synthetic-key-'.$id),
            'notification_type' => 'employees.d07_probe',
            'recipient_payload' => 'synthetic-recipient',
            'content_payload' => 'synthetic-content',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private static function insertInvalidAttempt(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        DB::table('notification_attempts')->insert([
            'id' => (string) Str::uuid(),
            'distribution_id' => (string) Str::uuid(),
            'attempt_number' => 1,
            'status' => 'processing',
            'result' => null,
            'claim_token' => (string) Str::uuid(),
            'started_at' => $now,
            'completed_at' => null,
            'execution_started_at' => null,
            'failure_category' => null,
            'result_code' => null,
            'result_message' => null,
            'provider_reference' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function arriveAtOptionalGate(
        array $parameters,
        string $key,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): void {
        if (! array_key_exists($key, $parameters)) {
            return;
        }

        $barrier->arriveAndWait(
            gate: self::string($parameters, $key),
            participant: $workerId,
            metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
            timeoutSeconds: $timeout,
        );
    }

    private static function currentConnectionId(): int
    {
        $row = DB::selectOne('SELECT CONNECTION_ID() AS connection_id');

        return is_object($row) ? (int) ($row->connection_id ?? 0) : 0;
    }

    private static function connectionIsUsable(): bool
    {
        try {
            $row = DB::selectOne('SELECT 1 AS ok');

            return is_object($row) && (int) ($row->ok ?? 0) === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private static function rollBackOuterQuietly(): void
    {
        try {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } catch (Throwable) {
            try {
                DB::purge(DB::getDefaultConnection());
            } catch (Throwable) {
                // Le worker de scénario est abandonné proprement par son processus parent.
            }
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return list<string>
     */
    private static function uuidList(
        array $parameters,
        string $key,
        int $minimum,
        int $maximum,
    ): array {
        $values = $parameters[$key] ?? null;

        if (! is_array($values) || ! array_is_list($values) || count($values) < $minimum || count($values) > $maximum) {
            throw new RuntimeException('Liste d’identifiants du worker invalide.');
        }

        foreach ($values as $value) {
            if (! is_string($value) || ! Str::isUuid($value)) {
                throw new RuntimeException('Identifiant de ressource du worker invalide.');
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function emailExecutePauseThenFinalize(
        array $parameters,
        ProcessBarrier $barrier,
        string $workerId,
        int $connectionId,
        int $timeout,
    ): array {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $pauseGate = self::string($parameters, 'pause_gate');
        $claim = app(NotificationDistributionClaimer::class)->claim($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', ['distribution_id' => $distributionId], null];
        }

        try {
            $payload = app(NotificationPayloadLoader::class)->load($claim);
            $prepared = app(NotificationChannelExecutor::class)->prepare($payload);

            if (! app(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim)) {
                return ['execution_rejected', ['distribution_id' => $distributionId], null];
            }

            $executionResult = app(NotificationChannelExecutor::class)->execute($claim, $prepared);
        } catch (Throwable $exception) {
            return [
                'execution_failed',
                [
                    'distribution_id' => $distributionId,
                    'error_class' => basename(str_replace('\\', '/', $exception::class)),
                ],
                'execution_failed',
            ];
        }

        $providerReference = $executionResult->providerReference;
        $barrier->arriveAndWait(
            gate: $pauseGate,
            participant: $workerId,
            metadata: [
                'pid' => getmypid(),
                'connection_id' => $connectionId,
                'provider_reference_present' => $providerReference !== null,
            ],
            timeoutSeconds: $timeout,
        );

        try {
            app(NotificationDistributionFinalizer::class)->markSucceeded($claim, $providerReference);

            return [
                'finalized',
                [
                    'distribution_id' => $distributionId,
                    'attempt_id' => $claim->attemptId,
                    'provider_reference_present' => $providerReference !== null,
                ],
                null,
            ];
        } catch (Throwable $exception) {
            $row = DB::table('notification_distributions')->where('id', $distributionId)->first();
            $status = is_object($row) ? ($row->status ?? null) : null;
            $token = is_object($row) ? ($row->claim_token ?? null) : null;

            if ($status !== 'processing' || ! is_string($token) || ! hash_equals($token, $claim->claimToken)) {
                return ['fenced', ['distribution_id' => $distributionId, 'distribution_status' => $status], null];
            }

            return [
                'finalization_failed',
                [
                    'distribution_id' => $distributionId,
                    'error_class' => basename(str_replace('\\', '/', $exception::class)),
                ],
                'finalization_failed',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function emailExecuteThenFinalizeWithSqlFailure(array $parameters): array
    {
        $distributionId = self::uuid($parameters, 'distribution_id');
        $claim = app(NotificationDistributionClaimer::class)->claim($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            return ['not_claimed', ['distribution_id' => $distributionId], null];
        }

        try {
            $payload = app(NotificationPayloadLoader::class)->load($claim);
            $prepared = app(NotificationChannelExecutor::class)->prepare($payload);

            if (! app(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim)) {
                return ['execution_rejected', ['distribution_id' => $distributionId], null];
            }

            $executionResult = app(NotificationChannelExecutor::class)->execute($claim, $prepared);
        } catch (Throwable $exception) {
            return [
                'execution_failed',
                [
                    'distribution_id' => $distributionId,
                    'error_class' => basename(str_replace('\\', '/', $exception::class)),
                ],
                'execution_failed',
            ];
        }

        $providerReference = $executionResult->providerReference;
        $connectionName = DB::getDefaultConnection();
        $configurationKey = 'database.connections.'.$connectionName;
        $originalConfiguration = config($configurationKey);

        if (! is_array($originalConfiguration)) {
            throw new RuntimeException('Configuration SQL de test indisponible.');
        }

        config()->set($configurationKey.'.host', '127.0.0.1');
        config()->set($configurationKey.'.port', '1');
        DB::purge($connectionName);
        $finalizationFailed = false;

        try {
            app(NotificationDistributionFinalizer::class)->markSucceeded($claim, $providerReference);
        } catch (Throwable) {
            $finalizationFailed = true;
        } finally {
            config()->set($configurationKey, $originalConfiguration);
            DB::purge($connectionName);
        }

        if (! $finalizationFailed) {
            return [
                'unexpected_success',
                ['distribution_id' => $distributionId, 'attempt_id' => $claim->attemptId],
                'failure_injection_ineffective',
            ];
        }

        try {
            $guard = SqlServerGuard::fromEnvironment();
            $identity = $guard->verifyPdo(DB::connection($connectionName)->getPdo());
        } catch (Throwable) {
            return [
                'connection_not_restored',
                ['distribution_id' => $distributionId, 'connection_restored' => false],
                'connection_restore_failed',
            ];
        }

        return [
            'finalization_failed_connection_restored',
            [
                'distribution_id' => $distributionId,
                'attempt_id' => $claim->attemptId,
                'connection_restored' => true,
                'engine' => $identity['engine'],
                'engine_version' => $identity['version'],
                'provider_reference_present' => $providerReference !== null,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function requestDataForWorker(array $parameters, string $variant): NotificationRequestData
    {
        return new NotificationRequestData(
            producer: new NotificationProducerData('employees'),
            idempotencyKey: self::string($parameters, 'idempotency_key'),
            notificationType: 'employees.concurrency_probe',
            recipient: new NotificationRecipientData(self::integer($parameters, 'user_id', 1, PHP_INT_MAX)),
            channels: [NotificationChannel::Internal],
            content: new NotificationContentData(
                title: $variant === 'A' ? 'Concurrency variant A' : 'Concurrency variant B',
                body: 'Synthetic concurrency verification payload.',
            ),
        );
    }

    private static function databaseError(Throwable $exception): ?string
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof PDOException || ! is_array($current->errorInfo)) {
                continue;
            }

            $vendorCode = $current->errorInfo[1] ?? null;
            $sqlState = $current->errorInfo[0] ?? null;

            if ($vendorCode === 1213) {
                return '1213';
            }

            if ($sqlState === '40001') {
                return '40001';
            }

            if ($vendorCode === 1205) {
                return '1205';
            }
        }

        return null;
    }

    private static function safeErrorCode(Throwable $exception): string
    {
        if ($exception instanceof ProcessTimedOutException) {
            return 'process_timeout';
        }

        if ($exception instanceof PDOException) {
            return match (self::databaseError($exception)) {
                '1213', '40001' => 'deadlock',
                '1205' => 'lock_wait_timeout',
                default => 'database_error',
            };
        }

        return 'worker_error';
    }

    /**
     * @return array<string, mixed>
     */
    private static function readSpec(string $path): array
    {
        $root = realpath(sys_get_temp_dir().DIRECTORY_SEPARATOR.'rc246-notification-concurrency');
        $resolvedPath = realpath($path);

        if (
            ! is_string($root)
            || ! is_string($resolvedPath)
            || ! str_starts_with(strtolower($resolvedPath), strtolower($root.DIRECTORY_SEPARATOR))
            || is_link($path)
        ) {
            throw new RuntimeException('Fichier de contexte hors du répertoire de test privé.');
        }

        $size = filesize($resolvedPath);

        if (! is_int($size) || $size < 1 || $size > 65536) {
            throw new RuntimeException('Taille du contexte de worker invalide.');
        }

        $contents = file_get_contents($resolvedPath);

        if (! is_string($contents)) {
            throw new RuntimeException('Lecture du contexte de worker impossible.');
        }

        $spec = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);

        if (! is_array($spec)) {
            throw new RuntimeException('Contexte de worker invalide.');
        }

        $requiredStrings = [
            'scenario_id',
            'scenario_code',
            'worker_id',
            'operation',
            'boot_gate',
            'directory',
        ];

        foreach ($requiredStrings as $key) {
            if (! is_string($spec[$key] ?? null)) {
                throw new RuntimeException('Champ requis du contexte de worker invalide.');
            }
        }

        if (
            ! Str::isUuid($spec['scenario_id'])
            || preg_match('/^[CDE]-[0-9]{2}$/D', $spec['scenario_code']) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $spec['worker_id']) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $spec['boot_gate']) !== 1
            || ! in_array($spec['operation'], [
                'claim',
                'register_idempotency',
                'claim_pause_then_guard',
                'maintenance',
                'resolve_uncertain_command',
                'dispatch_due',
                'claim_mark_pause',
                'claim_mark_pause_finalize',
                'claim_mark_pause_race',
                'deadlock_pair',
                'maintenance_lock_race',
                'reserve_pause_publication',
                'finalize_with_process_sql_failure',
                'finalize_claim',
                'resolve_uncertain',
                'reconcile_stale',
                'unique_insert_race',
                'claim_then_sql_failure',
                'finalize_then_distribution_update_failure',
                'claim_deadlock',
                'resolution_deadlock',
                'reconciliation_lock_blocker',
                'connection_loss_transaction',
                'connection_witness',
                'lock_holder',
                'lock_timeout_victim',
                'rollback_then_reclaim',
                'email_execute_pause_then_finalize',
                'email_execute_then_finalize_with_sql_failure',
                'storage_replace',
            ], true)
        ) {
            throw new RuntimeException('Identité ou opération du worker invalide.');
        }

        $directory = realpath($spec['directory']);
        $specDirectory = realpath(dirname($resolvedPath));

        if (! is_string($directory) || ! is_string($specDirectory) || $directory !== $specDirectory) {
            throw new RuntimeException('Répertoire de scénario incohérent.');
        }

        if (
            ! is_int($spec['timeout_seconds'] ?? null)
            || $spec['timeout_seconds'] < 1
            || $spec['timeout_seconds'] > 600
            || ! is_int($spec['stale_after_seconds'] ?? null)
            || $spec['stale_after_seconds'] < 1
            || $spec['stale_after_seconds'] > 60
            || ! is_array($spec['parameters'] ?? null)
        ) {
            throw new RuntimeException('Paramètres de contrôle du worker invalides.');
        }

        $engine = self::environmentValue('SQL_INTEGRATION_ENGINE');
        $version = self::environmentValue('SQL_INTEGRATION_VERSION');

        if (
            ! in_array($engine, ['mysql', 'mariadb'], true)
            || ! is_string($version)
            || ! in_array([$engine, $version], [['mysql', '8.4'], ['mariadb', '11.4']], true)
        ) {
            throw new RuntimeException('Cible SQL du worker invalide.');
        }

        $spec['directory'] = $directory;
        $spec['engine'] = $engine;
        $spec['engine_version'] = $version;

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function storageReplace(array $parameters): array
    {
        $documentId = self::uuid($parameters, 'document_id');
        $contents = self::string($parameters, 'contents');
        $fileName = self::string($parameters, 'file_name');
        $mimeType = self::string($parameters, 'mime_type');
        $storageRoot = self::string($parameters, 'storage_root');

        config()->set([
            'filesystems.disks.local.driver' => 'local',
            'filesystems.disks.local.root' => $storageRoot,
            'filesystems.disks.local.throw' => false,
            'filesystems.disks.local.report' => false,
            'storage.documents.max_file_size_bytes' => 10 * 1024 * 1024,
        ]);
        app('filesystem')->forgetDisk('local');

        $metadata = app(StorageService::class)->replace(new ReplaceDocumentData(
            new DocumentIdentifierData($documentId),
            new DocumentUploadData($fileName, $mimeType, $contents),
        ));

        return [
            'replaced',
            [
                'document_id' => $metadata->documentId,
                'version_id' => $metadata->currentVersion->versionId,
                'version_number' => $metadata->currentVersion->versionNumber,
                'version_count' => $metadata->versionCount,
            ],
            null,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function string(array $parameters, string $key): string
    {
        $value = $parameters[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new RuntimeException('Paramètre de worker manquant ou invalide.');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function integer(array $parameters, string $key, int $minimum, int $maximum): int
    {
        $value = $parameters[$key] ?? null;

        if (! is_int($value) || $value < $minimum || $value > $maximum) {
            throw new RuntimeException('Paramètre entier du worker invalide.');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function uuid(array $parameters, string $key): string
    {
        $value = self::string($parameters, $key);

        if (! Str::isUuid($value)) {
            throw new RuntimeException('Identifiant de ressource du worker invalide.');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private static function email(array $parameters, string $key): string
    {
        $value = self::string($parameters, $key);

        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Adresse d’acteur de test invalide.');
        }

        return $value;
    }

    private static function environmentValue(string $key): ?string
    {
        $value = getenv($key);

        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function useInMemoryDispatcher(): void
    {
        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')
            ->zeroOrMoreTimes()
            ->andReturnUsing(static function (mixed $job): mixed {
                if (! $job instanceof SendNotificationDistribution) {
                    throw new RuntimeException('Le scheduler a soumis un job inattendu.');
                }

                return $job;
            });
        app()->instance(Dispatcher::class, $dispatcher);
    }
}
