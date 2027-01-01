<?php

declare(strict_types=1);

use App\Models\User;
use App\Shared\Notifications\Channels\IdempotentDatabaseChannel;
use App\Shared\Notifications\Channels\NotificationMessage;
use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationTransportTrace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\Process\ProtectedProcessInput;

$payloadPath = $argv[1] ?? '';
$basePath = dirname(__DIR__, 3);

require $basePath.'/vendor/autoload.php';

try {
    $payload = ProtectedProcessInput::readAndConsume((string) $payloadPath);
    $config = is_array($payload['config'] ?? null) ? $payload['config'] : [];
    $messageConfig = is_array($payload['message'] ?? null) ? $payload['message'] : [];

    if ($config === [] || $messageConfig === []) {
        throw new RuntimeException('Charge utile du worker du canal interne incomplète.');
    }
} catch (Throwable) {
    fwrite(STDERR, "Invalid protected payload.\n");
    exit(1);
}

$env = [
    'APP_ENV' => 'testing',
    'APP_KEY' => (string) ($config['app_key'] ?? ''),
    'APP_DEBUG' => 'false',
    'APP_TIMEZONE' => 'Europe/Paris',
    'DB_CONNECTION' => (string) ($config['driver'] ?? ''),
    'DB_HOST' => (string) ($config['host'] ?? ''),
    'DB_PORT' => (string) ($config['port'] ?? ''),
    'DB_DATABASE' => (string) ($config['database'] ?? ''),
    'DB_USERNAME' => (string) ($config['username'] ?? ''),
    'DB_PASSWORD' => (string) ($config['password'] ?? ''),
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
];

foreach ($env as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

/** @var Application $app */
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
$recipientId = (int) ($messageConfig['recipient_id'] ?? 0);
$distributionId = (string) ($messageConfig['distribution_id'] ?? '');
$title = (string) ($messageConfig['title'] ?? '');
$body = (string) ($messageConfig['body'] ?? '');

echo 'CONNECTION='.$connectionId."\n";

if (! fflush(STDOUT)) {
    fwrite(STDERR, "Unable to flush connection identifier.\n");
    exit(1);
}

try {
    $recipient = User::query()->findOrFail($recipientId);
    $distribution = NotificationDistribution::query()->findOrFail($distributionId);
    $attempt = NotificationAttempt::query()
        ->where('distribution_id', $distributionId)
        ->orderByDesc('attempt_number')
        ->firstOrFail();

    $message = new NotificationMessage(
        notificationType: 'employees.contract_expiring',
        content: new NotificationContentData($title, $body),
        distributionId: $distributionId,
        attemptId: $attempt->id,
        claimToken: (string) $distribution->claim_token,
        attemptNumber: (int) $distribution->attempt_count,
        transportTrace: new NotificationTransportTrace,
    );

    $existing = $app->make(IdempotentDatabaseChannel::class)->send($recipient, $message);

    echo json_encode([
        'result' => 'success',
        'notification_id' => $existing->id,
    ], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $exception) {
    $previous = $exception->getPrevious();
    $errorInfo = $exception instanceof PDOException
        ? ($exception->errorInfo ?? [])
        : ($previous instanceof PDOException ? ($previous->errorInfo ?? []) : []);

    echo json_encode([
        'result' => 'error',
        'exception_class' => $exception::class,
        'previous_class' => $previous instanceof Throwable ? $previous::class : null,
        'sqlstate' => $errorInfo[0] ?? null,
        'native_code' => $errorInfo[1] ?? null,
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
}
