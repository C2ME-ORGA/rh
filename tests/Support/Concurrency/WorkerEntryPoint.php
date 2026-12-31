<?php

namespace Tests\Support\Concurrency;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationIdempotencyConflictException;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use App\Shared\Notifications\Services\NotificationMaintenanceService;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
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

            config()->set([
                'queue.default' => 'sync',
                'cache.default' => 'array',
                'session.driver' => 'array',
                'mail.default' => 'array',
                'notifications.reconciliation.stale_after_seconds' => $spec['stale_after_seconds'],
            ]);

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
            'claim' => self::claim($parameters),
            'register_idempotency' => self::registerIdempotency($spec, $parameters),
            'claim_pause_then_guard' => self::claimPauseThenGuard(
                $parameters,
                $barrier,
                $workerId,
                $connectionId,
                $timeout,
            ),
            'maintenance' => self::maintenance($parameters),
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
            default => throw new RuntimeException('Opération de worker non autorisée.'),
        };
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{0: string, 1: array<string, mixed>, 2: string|null}
     */
    private static function claim(array $parameters): array
    {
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
    private static function maintenance(array $parameters): array
    {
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
                    metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
                    timeoutSeconds: $timeout,
                );

                self::incrementLockedDistribution($second);
            });
        } catch (Throwable $exception) {
            $databaseError = self::databaseError($exception);

            if ($databaseError !== '1213' && $databaseError !== '40001') {
                return [
                    'transaction_failed',
                    ['database_error_code' => $databaseError],
                    'unexpected_transaction_error',
                ];
            }

            return [
                'deadlock_victim',
                ['sql_state_or_vendor_code' => $databaseError],
                null,
            ];
        }

        return ['transaction_committed', ['database_error_code' => null], null];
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
                    metadata: ['pid' => getmypid(), 'connection_id' => $connectionId],
                    timeoutSeconds: $timeout,
                );

                return app(NotificationMaintenanceService::class)->run(10);
            });
        } catch (Throwable) {
            return [
                'maintenance_aborted_during_lock_race',
                ['transaction_rolled_back' => true],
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
            || preg_match('/^C-[0-9]{2}$/D', $spec['scenario_code']) !== 1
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
