<?php

namespace Tests\Integration\Notifications\Infrastructure;

use App\Models\User;
use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationMaintenanceService;
use App\Shared\Notifications\Services\NotificationRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Integration\SqlNotificationTestCase;
use Tests\Support\Concurrency\ConcurrencyProfile;
use Tests\Support\Concurrency\ProcessBarrier;
use Tests\Support\Concurrency\ScenarioContext;
use Tests\Support\Concurrency\WorkerProcess;
use Tests\Support\Concurrency\WorkerResult;
use Tests\Support\Infrastructure\InfrastructureEnvironment;
use Tests\Support\Infrastructure\MailpitClient;
use Tests\Support\Infrastructure\ProgrammableSmtpServer;
use Tests\Support\Infrastructure\QueueWorkerProcess;
use Tests\Support\Infrastructure\RedisServiceControl;
use Tests\Support\Infrastructure\TemporaryEncryptionKeys;
use Throwable;

abstract class NotificationInfrastructureTestCase extends SqlNotificationTestCase
{
    use TemporaryEncryptionKeys;

    protected MailpitClient $mailpit;

    protected ?RedisServiceControl $redisControl = null;

    protected string $redisVersion = '';

    protected string $mailpitVersion = '';

    /**
     * @var list<ProgrammableSmtpServer>
     */
    private array $smtpServers = [];

    /**
     * @var list<QueueWorkerProcess>
     */
    private array $queueWorkers = [];

    /**
     * @var list<WorkerProcess>
     */
    private array $workerProcesses = [];

    /**
     * @var list<ScenarioContext>
     */
    private array $workerContexts = [];

    private int $workerSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureInfrastructure();
        $this->configureTemporaryEncryption();
        $this->redisControl = RedisServiceControl::fromEnvironment();

        if (! $this->redisControl->isAvailable()) {
            throw new RuntimeException(
                'Le Redis temporaire dédié aux tests E n’est pas disponible. Démarrez le service isolé avant la suite.',
            );
        }

        $this->redisControl->assertIsolatedTestInstance();
        $this->redisControl->flushDatabases();
        $this->redisVersion = $this->redisControl->version();
        $this->mailpit = MailpitClient::fromEnvironment();
        $this->mailpit->clear();
        $this->mailpitVersion = (string) ($this->mailpit->info()['Version'] ?? 'unknown');
    }

    protected function tearDown(): void
    {
        $cleanupFailure = null;

        foreach ($this->workerProcesses as $worker) {
            try {
                $worker->terminate('infrastructure_teardown');
            } catch (Throwable $exception) {
                $cleanupFailure ??= $exception;
            }
        }

        foreach ($this->queueWorkers as $worker) {
            try {
                $worker->terminate();
            } catch (Throwable $exception) {
                $cleanupFailure ??= $exception;
            }
        }

        foreach ($this->smtpServers as $server) {
            try {
                $server->stop();
            } catch (Throwable $exception) {
                $cleanupFailure ??= $exception;
            }
        }

        foreach ($this->workerContexts as $context) {
            try {
                $context->cleanup();
            } catch (Throwable) {
                // Nettoyage best effort du répertoire temporaire du scénario.
            }
        }

        try {
            if ($this->redisControl instanceof RedisServiceControl) {
                if (! $this->redisControl->isAvailable()) {
                    $this->redisControl->start();
                }

                $this->redisControl->flushDatabases();
            }
        } catch (Throwable $exception) {
            $cleanupFailure ??= $exception;
        }

        try {
            if (isset($this->mailpit)) {
                $this->mailpit->clear();
            }
        } catch (Throwable) {
            // Le service Mailpit peut être indisponible dans un scénario de panne volontaire.
        }

        $this->smtpServers = [];
        $this->queueWorkers = [];
        $this->workerProcesses = [];
        $this->workerContexts = [];

        try {
            parent::tearDown();
        } finally {
            if ($cleanupFailure instanceof Throwable) {
                throw $cleanupFailure;
            }
        }
    }

    protected function queueName(): string
    {
        return 'notifications-e';
    }

    protected function createSyntheticRecipient(string $prefix = 'e-recipient'): User
    {
        return User::factory()->create([
            'email' => sprintf('%s-%s@example.test', $prefix, Str::uuid()),
        ]);
    }

    /**
     * @param  list<NotificationChannel>  $channels
     */
    protected function notificationRequest(
        int $userId,
        array $channels = [NotificationChannel::Internal],
        ?string $idempotencyKey = null,
        string $title = 'Notification E synthétique',
        string $body = 'Contenu synthétique de test d’infrastructure.',
    ): NotificationRequestData {
        return new NotificationRequestData(
            producer: new NotificationProducerData('employees'),
            idempotencyKey: $idempotencyKey ?? 'e-'.Str::uuid(),
            notificationType: 'employees.e_infrastructure_probe',
            recipient: new NotificationRecipientData($userId),
            channels: $channels,
            content: new NotificationContentData($title, $body),
        );
    }

    protected function dispatch(NotificationRequestData $request): NotificationRequestResultData
    {
        return app(NotificationDispatcher::class)->dispatch($request);
    }

    protected function dispatchInternal(?string $idempotencyKey = null): NotificationRequestResultData
    {
        $recipient = $this->createSyntheticRecipient();

        return $this->dispatch($this->notificationRequest(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            idempotencyKey: $idempotencyKey,
        ));
    }

    protected function dispatchEmail(?string $idempotencyKey = null): NotificationRequestResultData
    {
        $recipient = $this->createSyntheticRecipient();

        return $this->dispatch($this->notificationRequest(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            idempotencyKey: $idempotencyKey,
        ));
    }

    protected function configureMail(string $host, int $port, int $timeoutSeconds = 10): void
    {
        config()->set([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.timeout' => $timeoutSeconds,
            'mail.mailers.smtp.username' => null,
            'mail.mailers.smtp.password' => null,
            'mail.mailers.smtp.scheme' => null,
            'mail.mailers.smtp.url' => null,
            'mail.from.address' => 'notifications@example.test',
            'mail.from.name' => 'RH C2ME Tests',
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function mailEnvironment(string $host, int $port, int $timeoutSeconds = 10): array
    {
        return [
            'MAIL_MAILER' => 'smtp',
            'MAIL_HOST' => $host,
            'MAIL_PORT' => (string) $port,
            'MAIL_TIMEOUT' => (string) $timeoutSeconds,
            'MAIL_SCHEME' => '',
            'MAIL_FROM_ADDRESS' => 'notifications@example.test',
            'MAIL_FROM_NAME' => 'RH C2ME Tests',
        ];
    }

    protected function queuePendingSize(): int
    {
        return (int) Queue::connection('redis')->pendingSize($this->queueName());
    }

    protected function queueDelayedSize(): int
    {
        return (int) Queue::connection('redis')->delayedSize($this->queueName());
    }

    protected function queueReservedSize(): int
    {
        return (int) Queue::connection('redis')->reservedSize($this->queueName());
    }

    protected function clearRedisQueue(): void
    {
        $this->redisControl?->assertIsolatedTestInstance();
        Queue::connection('redis')->clear($this->queueName());
    }

    /**
     * @param  array<string, string>  $environment
     * @return list<QueueWorkerProcess>
     */
    protected function startQueueWorkers(
        int $count,
        array $environment = [],
        int $processTimeoutSeconds = 120,
        int $workerTimeoutSeconds = 60,
    ): array {
        $workers = [];

        for ($index = 1; $index <= $count; $index++) {
            $worker = new QueueWorkerProcess(
                queue: $this->queueName(),
                environment: $environment,
                timeoutSeconds: $workerTimeoutSeconds,
                processTimeoutSeconds: $processTimeoutSeconds,
                tries: 1,
                workerTimeout: $workerTimeoutSeconds,
                sleep: 0,
            );
            $this->queueWorkers[] = $worker;
            $worker->start();
            $workers[] = $worker;
        }

        return $workers;
    }

    /**
     * @param  list<QueueWorkerProcess>  $workers
     * @return list<array<string, mixed>>
     */
    protected function collectQueueWorkers(array $workers): array
    {
        $results = [];

        foreach ($workers as $worker) {
            $worker->wait();
            $results[] = $worker->result();
        }

        return $results;
    }

    /**
     * @param  array<string, string>  $environment
     * @return list<array<string, mixed>>
     */
    protected function runQueueWorkers(
        int $count,
        array $environment = [],
        int $processTimeoutSeconds = 120,
        int $workerTimeoutSeconds = 60,
    ): array {
        return $this->collectQueueWorkers($this->startQueueWorkers(
            $count,
            $environment,
            $processTimeoutSeconds,
            $workerTimeoutSeconds,
        ));
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return array{exit_code: int, stdout: string, stderr: string, duration_ms: float}
     */
    protected function runArtisan(array $arguments, array $environment = [], int $timeoutSeconds = 60): array
    {
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), ...$arguments],
            base_path(),
            InfrastructureEnvironment::processEnvironment($environment),
            null,
            $timeoutSeconds,
        );
        $startedAt = microtime(true);
        $process->run();

        return [
            'exit_code' => $process->getExitCode() ?? 255,
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 3),
        ];
    }

    /**
     * @return array{expired: int, reconciled: int, dispatched: int}
     */
    protected function runMaintenance(int $limit = 1000): array
    {
        return app(NotificationMaintenanceService::class)->run($limit);
    }

    protected function startSmtpServer(string $mode = 'accept', array $options = []): ProgrammableSmtpServer
    {
        $server = new ProgrammableSmtpServer($mode, $options);
        $server->start();
        $this->smtpServers[] = $server;

        return $server;
    }

    protected function stopSmtpServer(ProgrammableSmtpServer $server): void
    {
        $server->stop();
        $this->smtpServers = array_values(array_filter(
            $this->smtpServers,
            static fn (ProgrammableSmtpServer $candidate): bool => $candidate !== $server,
        ));
    }

    protected function launchInfrastructureWorker(
        string $scenarioCode,
        string $workerId,
        string $operation,
        array $parameters,
        array $environment = [],
    ): array {
        $context = ScenarioContext::create($scenarioCode);
        $this->workerContexts[] = $context;
        $profile = ConcurrencyProfile::fromEnvironment();
        $bootGate = 'boot-'.$workerId;
        $specPath = $context->writeWorkerSpec(
            workerId: $workerId,
            operation: $operation,
            bootGate: $bootGate,
            parameters: $parameters,
            profile: $profile,
        );
        $workerEnvironment = array_merge(
            InfrastructureEnvironment::processEnvironment(),
            [
                'QUEUE_CONNECTION' => 'sync',
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
            ],
            $environment,
        );
        $process = new WorkerProcess(
            context: $context,
            workerId: $workerId,
            operation: $operation,
            specPath: $specPath,
            timeoutSeconds: $profile->processTimeoutSeconds,
            environment: $workerEnvironment,
        );
        $this->workerProcesses[] = $process;
        $process->start();
        $barrier = new ProcessBarrier($context->directory);
        $barrier->waitForParticipants(
            gate: $bootGate,
            participants: [$workerId],
            timeoutSeconds: $profile->processTimeoutSeconds,
            monitor: static function () use ($process): void {
                if ($process->isTerminated()) {
                    throw new RuntimeException('Un worker E s’est terminé avant sa barrière de démarrage.');
                }
            },
        );
        $barrier->release($bootGate);

        return [
            'context' => $context,
            'process' => $process,
            'worker_id' => $workerId,
        ];
    }

    /**
     * @return array<string, array<string, int|string|null>>
     */
    protected function awaitWorkerGate(
        ScenarioContext $context,
        string $gate,
        array $participants,
        int $timeoutSeconds = 20,
        ?callable $monitor = null,
    ): array {
        $barrier = new ProcessBarrier($context->directory);

        return $barrier->waitForParticipants(
            $gate,
            $participants,
            $timeoutSeconds,
            $monitor !== null ? static function (array $arrived) use ($monitor): void {
                $monitor($arrived);
            } : null,
        );
    }

    protected function releaseWorkerGate(ScenarioContext $context, string $gate): void
    {
        (new ProcessBarrier($context->directory))->release($gate);
    }

    protected function collectInfrastructureWorker(WorkerProcess $process, int $timeoutSeconds = 30): WorkerResult
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while ($process->poll()) {
            if (microtime(true) >= $deadline) {
                return $process->terminate('infrastructure_worker_timeout');
            }

            usleep(20_000);
        }

        return $process->collect();
    }

    /**
     * @param  array{distribution_id: string, attempt_id: string}  $state
     */
    protected function markAttemptStale(string $distributionId, string $attemptId): void
    {
        $stale = now()->subMinutes(10);

        DB::table('notification_attempts')->where('id', $attemptId)->update([
            'started_at' => $stale,
            'execution_started_at' => $stale,
            'updated_at' => now(),
        ]);
        DB::table('notification_distributions')->where('id', $distributionId)->update([
            'last_attempt_at' => $stale,
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array{distribution_id: string, recipient: User}
     */
    protected function createEmailDistributionFixture(?User $recipient = null): array
    {
        $recipient ??= $this->createSyntheticRecipient('email-fixture');
        $registered = app(NotificationRegistry::class)->register(
            $this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                idempotencyKey: 'email-fixture-'.Str::uuid(),
            ),
            $recipient->email,
        );

        return [
            'distribution_id' => $registered->distributions[0]->distributionId,
            'recipient' => $recipient,
        ];
    }

    /**
     * @return array{distribution_id: string, attempt_id: string, recipient: User}
     */
    protected function createStaleProcessingEmailFixture(): array
    {
        $recipient = $this->createSyntheticRecipient('stale-fixture');
        $registered = app(NotificationRegistry::class)->register(
            $this->notificationRequest(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                idempotencyKey: 'stale-'.Str::uuid(),
            ),
            $recipient->email,
        );
        $distributionId = $registered->distributions[0]->distributionId;
        $claim = app(NotificationDistributionClaimer::class)->claim($distributionId);

        if ($claim === null) {
            throw new RuntimeException('La distribution email de fixture n’a pas été revendiquée.');
        }

        if (! app(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim)) {
            throw new RuntimeException('Le marqueur d’exécution de fixture n’a pas été persisté.');
        }

        $this->markAttemptStale($distributionId, $claim->attemptId);

        return [
            'distribution_id' => $distributionId,
            'attempt_id' => $claim->attemptId,
            'recipient' => $recipient,
        ];
    }

    protected function waitUntil(callable $condition, float $timeoutSeconds = 5.0, string $message = 'Condition d’infrastructure non satisfaite.'): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if ($condition()) {
                return;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException($message);
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, bool>  $invariants
     */
    protected function reportInfrastructure(string $scenario, array $metrics, array $invariants): void
    {
        fwrite(STDOUT, json_encode([
            'scenario' => $scenario,
            'engine' => $this->sqlServerEngine,
            'server_version' => $this->sqlServerRawVersion,
            'php_version' => PHP_VERSION,
            'redis_version' => $this->redisVersion,
            'mailpit_version' => $this->mailpitVersion,
            'metrics' => $metrics,
            'invariants' => $invariants,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }

    protected function configureInfrastructure(): void
    {
        $redisHost = InfrastructureEnvironment::redisHost();
        $redisPort = (string) InfrastructureEnvironment::redisPort();

        config()->set([
            'app.name' => 'RH C2ME',
            'app.url' => 'https://rh.test',
            'database.redis' => [
                'client' => 'phpredis',
                'options' => [
                    'cluster' => 'redis',
                    'prefix' => InfrastructureEnvironment::REDIS_PREFIX,
                    'persistent' => false,
                ],
                'default' => [
                    'host' => $redisHost,
                    'port' => $redisPort,
                    'username' => null,
                    'password' => null,
                    'database' => '0',
                    'url' => null,
                    'prefix' => InfrastructureEnvironment::REDIS_PREFIX,
                    'max_retries' => 1,
                    'backoff_algorithm' => 'decorrelated_jitter',
                    'backoff_base' => 50,
                    'backoff_cap' => 100,
                ],
                'cache' => [
                    'host' => $redisHost,
                    'port' => $redisPort,
                    'username' => null,
                    'password' => null,
                    'database' => '1',
                    'url' => null,
                    'prefix' => InfrastructureEnvironment::REDIS_PREFIX,
                    'max_retries' => 1,
                    'backoff_algorithm' => 'decorrelated_jitter',
                    'backoff_base' => 50,
                    'backoff_cap' => 100,
                ],
            ],
            'queue.default' => 'redis',
            'queue.connections.redis' => [
                'driver' => 'redis',
                'connection' => 'default',
                'queue' => $this->queueName(),
                'retry_after' => 90,
                'block_for' => null,
                'after_commit' => false,
            ],
            'queue.failed' => [
                'driver' => 'database-uuids',
                'database' => config('database.default'),
                'table' => 'failed_jobs',
            ],
            'cache.default' => 'array',
            'cache.prefix' => InfrastructureEnvironment::REDIS_PREFIX,
            'session.driver' => 'array',
            'mail.default' => 'array',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => null,
                'url' => null,
                'host' => '127.0.0.1',
                'port' => InfrastructureEnvironment::mailpitSmtpPort(),
                'username' => null,
                'password' => null,
                'timeout' => 10,
                'local_domain' => 'localhost',
            ],
            'mail.from' => [
                'address' => 'notifications@example.test',
                'name' => 'RH C2ME Tests',
            ],
            'notifications.reconciliation.stale_after_seconds' => 1,
            'notifications.operations.status_cache_store' => null,
            'notifications.operations.schedule_lock_store' => null,
            'notifications.operations.schedule_on_one_server' => false,
        ]);
    }
}
