<?php

namespace Tests\Integration\Notifications\Transactions;

use App\Models\User;
use App\Shared\Notifications\Channels\IdempotentDatabaseChannel;
use App\Shared\Notifications\Channels\NotificationMessage;
use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Models\EncryptedDatabaseNotification;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationProcessingException;
use App\Shared\Notifications\Support\NotificationTransportTrace;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;
use Tests\Support\Process\ProtectedProcessInput;

final class InternalChannelTransactionTest extends TransactionTestCase
{
    public function test_unique_collision_uses_current_read_and_keeps_outer_transaction_and_fencing_locks(): void
    {
        $delivery = $this->createInternalDelivery();
        $recipient = $delivery['recipient'];
        $message = $delivery['message'];
        $attemptId = $message->id;
        $distributionId = $message->distributionId;
        $attributes = $this->nativeNotificationAttributes($message, $recipient);
        $independentConnection = $this->independentConnection();
        $independentConnection->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $transactionResult = DB::transaction(function () use (
            $attributes,
            $attemptId,
            $distributionId,
            $independentConnection,
            $message,
            $recipient,
        ): array {
            $this->assertSame(1, DB::transactionLevel());
            $this->assertNull(DB::table('notifications')->where('id', $attemptId)->first());

            $this->insertNativeNotification($independentConnection, $attributes);

            $this->assertNull(
                DB::table('notifications')->where('id', $attemptId)->first(),
                'La lecture ordinaire doit encore voir le snapshot REPEATABLE READ antérieur.',
            );

            DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->update(['dispatch_count' => 7]);

            $existing = $this->app->make(IdempotentDatabaseChannel::class)->send($recipient, $message);
            $levelAfterChannel = DB::transactionLevel();
            $distributionLock = $this->probeExclusiveLock($independentConnection, 'notification_distributions', $distributionId);
            $attemptLock = $this->probeExclusiveLock($independentConnection, 'notification_attempts', $attemptId);

            DB::table('notification_distributions')
                ->where('id', $distributionId)
                ->update(['updated_at' => now()]);

            return [
                'existing_id' => $existing->id,
                'level_after_channel' => $levelAfterChannel,
                'distribution_lock' => $distributionLock,
                'attempt_lock' => $attemptLock,
            ];
        });

        $this->assertSame($attemptId, $transactionResult['existing_id']);
        $this->assertSame(1, $transactionResult['level_after_channel']);
        $this->assertSame(
            ['locked' => false, 'sqlstate' => 'HY000', 'native_code' => 1205],
            $transactionResult['distribution_lock'],
        );
        $this->assertSame(
            ['locked' => false, 'sqlstate' => 'HY000', 'native_code' => 1205],
            $transactionResult['attempt_lock'],
        );
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame(
            $attemptId,
            (string) DB::table('notifications')->where('id', $attemptId)->value('id'),
        );
        $this->assertSame(
            7,
            (int) DB::table('notification_distributions')->where('id', $distributionId)->value('dispatch_count'),
        );
        $this->assertSame('processing', DB::table('notification_distributions')->where('id', $distributionId)->value('status'));
        $this->assertSame('processing', DB::table('notification_attempts')->where('id', $attemptId)->value('status'));

        $independentConnection->exec('SET SESSION innodb_lock_wait_timeout = 2');
        $this->assertSame(
            ['locked' => true, 'sqlstate' => null, 'native_code' => null],
            $this->probeExclusiveLock($independentConnection, 'notification_distributions', $distributionId),
        );
    }

    public function test_divergent_primary_key_collision_is_rejected_without_overwriting(): void
    {
        $delivery = $this->createInternalDelivery();
        $recipient = $delivery['recipient'];
        $message = $delivery['message'];
        $attemptId = $message->id;
        $distributionId = $message->distributionId;
        $attributes = $this->nativeNotificationAttributes($message, $recipient);
        $attributes['data'] = $this->app->make(NotificationPayloadCipher::class)->encrypt([
            'title' => 'Contenu divergent',
            'body' => 'Ce contenu ne correspond pas à la tentative.',
            'action_label' => null,
            'action_url' => null,
        ]);
        $independentConnection = $this->independentConnection();
        $this->insertNativeNotification($independentConnection, $attributes);

        try {
            $this->app->make(IdempotentDatabaseChannel::class)->send($recipient, $message);
            $this->fail('Une notification divergente ne doit jamais être acceptée.');
        } catch (NotificationProcessingException $exception) {
            $this->assertSame('internal_idempotency_conflict', $exception->failureCode);
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('notifications')->count());
        $stored = EncryptedDatabaseNotification::query()->findOrFail($attemptId);
        $this->assertSame('Contenu divergent', $stored->data['title']);
        $this->assertSame('processing', DB::table('notification_distributions')->where('id', $distributionId)->value('status'));
        $this->assertSame('processing', DB::table('notification_attempts')->where('id', $attemptId)->value('status'));
    }

    public function test_another_unique_constraint_is_not_recovered_as_idempotency(): void
    {
        $delivery = $this->createInternalDelivery();
        $recipient = $delivery['recipient'];
        $message = $delivery['message'];
        $attemptId = $message->id;
        $distributionId = $message->distributionId;
        $attributes = $this->nativeNotificationAttributes($message, $recipient);
        $foreignId = (string) Str::uuid();

        DB::unprepared('CREATE UNIQUE INDEX rc246_notifications_type_unique_probe ON notifications (type)');
        $independentConnection = $this->independentConnection();
        $this->insertNativeNotification($independentConnection, [
            ...$attributes,
            'id' => $foreignId,
            'data' => $this->app->make(NotificationPayloadCipher::class)->encrypt([
                'title' => 'Notification tierce',
                'body' => 'Contenu tiers.',
                'action_label' => null,
                'action_url' => null,
            ]),
        ]);

        try {
            $this->app->make(IdempotentDatabaseChannel::class)->send($recipient, $message);
            $this->fail('Une violation d’un autre index unique ne doit pas être récupérée.');
        } catch (UniqueConstraintViolationException $exception) {
            $this->assertSame('rc246_notifications_type_unique_probe', $exception->index);
            $this->assertNotSame('PRIMARY', $exception->index);
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame($foreignId, (string) DB::table('notifications')->value('id'));
        $this->assertNull(DB::table('notifications')->where('id', $attemptId)->first());
        $this->assertSame('processing', DB::table('notification_distributions')->where('id', $distributionId)->value('status'));
        $this->assertSame('processing', DB::table('notification_attempts')->where('id', $attemptId)->value('status'));
    }

    public function test_lock_wait_timeout_is_not_masked_by_an_existing_matching_notification(): void
    {
        $delivery = $this->createInternalDelivery();
        $recipient = $delivery['recipient'];
        $message = $delivery['message'];
        $attemptId = $message->id;
        $distributionId = $message->distributionId;
        $attributes = $this->nativeNotificationAttributes($message, $recipient);
        $independentConnection = $this->independentConnection();
        $this->insertNativeNotification($independentConnection, $attributes);
        $originalTimeout = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS timeout')->timeout;

        $blocker = $this->independentConnection();
        $blocker->beginTransaction();
        $lock = $blocker->prepare('SELECT id FROM notification_distributions WHERE id = ? FOR UPDATE');
        $lock->execute([$distributionId]);
        $lock->fetch();

        try {
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            $this->app->make(IdempotentDatabaseChannel::class)->send($recipient, $message);
            $this->fail('Un timeout SQL ne doit jamais être converti en succès.');
        } catch (QueryException $exception) {
            $this->assertNotInstanceOf(UniqueConstraintViolationException::class, $exception);
            $previous = $exception->getPrevious();
            $this->assertInstanceOf(PDOException::class, $previous);
            $this->assertSame('HY000', $previous->errorInfo[0] ?? null);
            $this->assertSame(1205, $previous->errorInfo[1] ?? null);
        } finally {
            if ($blocker->inTransaction()) {
                $blocker->rollBack();
            }

            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$originalTimeout);
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame($attemptId, (string) DB::table('notifications')->value('id'));
        $this->assertSame('processing', DB::table('notification_distributions')->where('id', $distributionId)->value('status'));
        $this->assertSame('processing', DB::table('notification_attempts')->where('id', $attemptId)->value('status'));
    }

    public function test_deadlock_is_not_recovered_as_an_idempotency_collision(): void
    {
        $delivery = $this->createInternalDelivery();
        $recipient = $delivery['recipient'];
        $message = $delivery['message'];
        $attemptId = $message->id;
        $distributionId = $message->distributionId;
        $attributes = $this->nativeNotificationAttributes($message, $recipient);
        $now = now()->format('Y-m-d H:i:s');

        DB::table('notifications')->insert([
            ...$attributes,
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::statement('CREATE TABLE rc246_channel_deadlock_weights (id INT PRIMARY KEY) ENGINE=InnoDB');

        $config = DB::connection()->getConfig();
        $protectedPayload = ProtectedProcessInput::create([
            'host' => (string) $config['host'],
            'port' => (string) $config['port'],
            'database' => (string) $config['database'],
            'username' => (string) $config['username'],
            'password' => (string) $config['password'],
        ]);
        $payloadPath = $protectedPayload->path();
        $script = base_path('tests/Support/Notifications/internal-channel-deadlock-blocker.php');
        $process = null;
        $pipes = [];
        $caught = null;
        $childOutput = '';
        $childError = '';

        try {
            try {
                DB::transaction(function () use (
                    $distributionId,
                    $attemptId,
                    $recipient,
                    $message,
                    $payloadPath,
                    $script,
                    &$process,
                    &$pipes,
                ): void {
                    DB::table('notification_distributions')
                        ->where('id', $distributionId)
                        ->lockForUpdate()
                        ->first();
                    DB::table('notification_distributions')
                        ->where('id', $distributionId)
                        ->update(['dispatch_count' => 9]);
                    DB::table('notification_attempts')
                        ->where('id', $attemptId)
                        ->lockForUpdate()
                        ->first();

                    $descriptors = [
                        0 => ['pipe', 'r'],
                        1 => ['pipe', 'w'],
                        2 => ['pipe', 'w'],
                    ];
                    $process = proc_open(
                        [PHP_BINARY, $script, $payloadPath, $distributionId, $attemptId, 'rc246_channel_deadlock_weights'],
                        $descriptors,
                        $pipes,
                        base_path(),
                    );

                    if (! is_resource($process)) {
                        throw new RuntimeException('Impossible de démarrer le bloqueur de deadlock.');
                    }

                    fclose($pipes[0]);
                    $ready = trim((string) fgets($pipes[1]));

                    if ($ready !== 'LOCKED') {
                        throw new RuntimeException('Le bloqueur de deadlock n’a pas verrouillé la notification.');
                    }

                    $this->app->make(IdempotentDatabaseChannel::class)->send($recipient, $message);
                    $this->fail('Un deadlock InnoDB ne doit jamais être récupéré comme une collision d’idempotence.');
                });
            } catch (DeadlockException $exception) {
                $caught = $exception;
            }
        } finally {
            if (isset($pipes[1]) && is_resource($pipes[1])) {
                $childOutput = trim((string) stream_get_contents($pipes[1]));
                fclose($pipes[1]);
            }

            if (isset($pipes[2]) && is_resource($pipes[2])) {
                $childError = trim((string) stream_get_contents($pipes[2]));
                fclose($pipes[2]);
            }

            if (is_resource($process)) {
                proc_close($process);
            }

            $protectedPayload->cleanup();
        }

        $this->assertInstanceOf(DeadlockException::class, $caught);
        $this->assertStringContainsStringIgnoringCase('deadlock', $caught->getMessage());
        $this->assertSame('', $childError);
        $this->assertStringContainsString('CHILD_ACQUIRED_AFTER_PARENT_ROLLBACK', $childOutput);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame($attemptId, (string) DB::table('notifications')->value('id'));
        $this->assertSame(0, (int) DB::table('notification_distributions')->where('id', $distributionId)->value('dispatch_count'));
        $this->assertSame('processing', DB::table('notification_distributions')->where('id', $distributionId)->value('status'));
        $this->assertSame('processing', DB::table('notification_attempts')->where('id', $attemptId)->value('status'));
    }

    public function test_connection_loss_during_insert_is_not_recovered_as_success(): void
    {
        $delivery = $this->createInternalDelivery();
        $recipient = $delivery['recipient'];
        $message = $delivery['message'];
        $attemptId = $message->id;
        $distributionId = $message->distributionId;
        $attributes = $this->nativeNotificationAttributes($message, $recipient);
        $internalConnection = $this->independentConnection();
        $this->insertNativeNotification($internalConnection, $attributes);

        $blocker = $this->independentConnection();
        $blocker->beginTransaction();
        $lock = $blocker->prepare('SELECT id FROM notifications WHERE id = ? FOR UPDATE');
        $lock->execute([$attemptId]);
        $lock->fetch();

        $config = DB::connection()->getConfig();
        $protectedPayload = ProtectedProcessInput::create([
            'config' => [
                'app_key' => (string) config('app.key'),
                'driver' => DB::connection()->getDriverName(),
                'host' => (string) $config['host'],
                'port' => (string) $config['port'],
                'database' => (string) $config['database'],
                'username' => (string) $config['username'],
                'password' => (string) $config['password'],
            ],
            'message' => [
                'recipient_id' => (int) $recipient->getKey(),
                'distribution_id' => $distributionId,
                'title' => 'Titre canal interne',
                'body' => 'Corps canal interne',
            ],
        ]);
        $payloadPath = $protectedPayload->path();
        $script = base_path('tests/Support/Notifications/internal-channel-worker.php');
        $process = null;
        $pipes = [];
        $killed = false;
        $childOutput = '';
        $childError = '';

        try {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open(
                [PHP_BINARY, $script, $payloadPath],
                $descriptors,
                $pipes,
                base_path(),
            );

            if (! is_resource($process)) {
                throw new RuntimeException('Impossible de démarrer le worker du canal interne.');
            }

            fclose($pipes[0]);
            $firstLine = trim((string) fgets($pipes[1]));

            if (preg_match('/^CONNECTION=(\d+)$/D', $firstLine, $matches) !== 1) {
                throw new RuntimeException('Le worker du canal interne n’a pas publié son identifiant de connexion.');
            }

            $childConnectionId = (int) $matches[1];
            $this->waitForBlockedNotificationInsert($childConnectionId);
            $killer = $this->independentConnection();
            $killer->exec('KILL CONNECTION '.$childConnectionId);
            $killed = true;
        } finally {
            if (! $killed && is_resource($process)) {
                proc_terminate($process);
            }

            if (isset($pipes[1]) && is_resource($pipes[1])) {
                $childOutput = trim((string) stream_get_contents($pipes[1]));
                fclose($pipes[1]);
            }

            if (isset($pipes[2]) && is_resource($pipes[2])) {
                $childError = trim((string) stream_get_contents($pipes[2]));
                fclose($pipes[2]);
            }

            if (is_resource($process)) {
                proc_close($process);
            }

            $protectedPayload->cleanup();

            if ($blocker->inTransaction()) {
                $blocker->rollBack();
            }
        }

        $this->assertSame('', $childError);
        $childResult = json_decode($childOutput, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('error', $childResult['result'] ?? null);
        $this->assertContains(
            $childResult['exception_class'] ?? null,
            [PDOException::class, QueryException::class],
        );
        $this->assertSame('HY000', $childResult['sqlstate'] ?? null);
        $this->assertContains($childResult['native_code'] ?? null, [2006, 2013]);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertSame($attemptId, (string) DB::table('notifications')->value('id'));
        $this->assertSame('processing', DB::table('notification_distributions')->where('id', $distributionId)->value('status'));
        $this->assertSame('processing', DB::table('notification_attempts')->where('id', $attemptId)->value('status'));
    }

    /**
     * @return array{recipient: User, message: NotificationMessage}
     */
    private function createInternalDelivery(): array
    {
        $recipient = User::factory()->create([
            'email' => 'internal-channel-'.Str::uuid().'@example.test',
        ]);
        $distributionId = $this->createPlannedDistribution(['channel' => 'internal']);
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            throw new RuntimeException('La distribution interne de test n’a pas été revendiquée.');
        }

        if (! $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim)) {
            throw new RuntimeException('Le marqueur d’exécution interne n’a pas été écrit.');
        }

        $message = new NotificationMessage(
            notificationType: 'employees.contract_expiring',
            content: new NotificationContentData(
                title: 'Titre canal interne',
                body: 'Corps canal interne',
            ),
            distributionId: $claim->distributionId,
            attemptId: $claim->attemptId,
            claimToken: $claim->claimToken,
            attemptNumber: $claim->attemptNumber,
            transportTrace: new NotificationTransportTrace,
        );

        return [
            'recipient' => $recipient,
            'message' => $message,
        ];
    }

    /**
     * @return array{id: string, type: string, notifiable_type: string, notifiable_id: string, data: string}
     */
    private function nativeNotificationAttributes(NotificationMessage $message, User $recipient): array
    {
        return [
            'id' => $message->id,
            'type' => $message->databaseType($recipient),
            'notifiable_type' => $recipient->getMorphClass(),
            'notifiable_id' => (string) $recipient->getKey(),
            'data' => $this->app->make(NotificationPayloadCipher::class)->encrypt(
                $message->toDatabase($recipient),
            ),
        ];
    }

    private function independentConnection(): PDO
    {
        $connection = DB::connection();
        $config = $connection->getConfig();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Ce test nécessite une connexion MySQL ou MariaDB réelle.');
        }

        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                (string) $config['host'],
                (string) $config['port'],
                (string) $config['database'],
            ),
            (string) $config['username'],
            (string) $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ],
        );
    }

    /**
     * @param  array{id: string, type: string, notifiable_type: string, notifiable_id: string, data: string}  $attributes
     */
    private function insertNativeNotification(PDO $connection, array $attributes): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $statement = $connection->prepare(
            'INSERT INTO notifications '
            .'(id, type, notifiable_type, notifiable_id, data, read_at, updated_at, created_at) '
            .'VALUES (?, ?, ?, ?, ?, NULL, ?, ?)',
        );
        $statement->execute([
            $attributes['id'],
            $attributes['type'],
            $attributes['notifiable_type'],
            $attributes['notifiable_id'],
            $attributes['data'],
            $now,
            $now,
        ]);
    }

    private function waitForBlockedNotificationInsert(int $connectionId): void
    {
        $deadline = microtime(true) + 10;

        do {
            foreach (DB::select('SHOW PROCESSLIST') as $process) {
                $row = array_change_key_case((array) $process, CASE_LOWER);
                $id = (int) ($row['id'] ?? 0);
                $info = (string) ($row['info'] ?? '');

                if ($id === $connectionId && stripos($info, 'insert into') !== false && stripos($info, 'notifications') !== false) {
                    return;
                }
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('Le worker du canal interne n’a pas atteint l’insertion bloquée.');
    }

    /**
     * @return array{locked: bool, sqlstate: string|null, native_code: int|null}
     */
    private function probeExclusiveLock(PDO $connection, string $table, string $id): array
    {
        try {
            $statement = $connection->prepare(sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', $table));
            $statement->execute([$id]);
            $statement->fetch();

            return ['locked' => true, 'sqlstate' => null, 'native_code' => null];
        } catch (PDOException $exception) {
            return [
                'locked' => false,
                'sqlstate' => $exception->errorInfo[0] ?? null,
                'native_code' => $exception->errorInfo[1] ?? null,
            ];
        }
    }
}
