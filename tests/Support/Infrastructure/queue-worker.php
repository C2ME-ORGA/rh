<?php

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Concurrency\SqlStatementProbe;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$spec = null;
$exitCode = 1;
$processedJobs = 0;
$failedJobs = 0;
$exceptionCount = 0;
$errorClass = null;
$firstJobStartedAt = null;
$lastJobProcessedAt = null;
$finalizationSqlMs = 0.0;
$finalizationUpdates = 0;

try {
    if (PHP_SAPI !== 'cli' || count($argv) !== 2 || ! is_string($argv[1])) {
        throw new RuntimeException('Entrée CLI invalide.');
    }

    $decoded = base64_decode($argv[1], true);

    if ($decoded === false) {
        throw new RuntimeException('Spécification du worker invalide.');
    }

    $spec = json_decode($decoded, true, 32, JSON_THROW_ON_ERROR);

    if (
        ! is_array($spec)
        || ! is_string($spec['queue'] ?? null)
        || preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $spec['queue']) !== 1
        || ! is_int($spec['tries'] ?? null)
        || ! is_int($spec['timeout'] ?? null)
        || ! is_int($spec['sleep'] ?? null)
        || ! is_int($spec['memory'] ?? null)
        || ! is_bool($spec['stop_when_empty'] ?? null)
    ) {
        throw new RuntimeException('Paramètres du worker invalides.');
    }

    $application = require dirname(__DIR__, 3).'/bootstrap/app.php';
    $application->make(ConsoleKernel::class)->bootstrap();

    $events = $application['events'];

    $events->listen(JobProcessing::class, static function () use (&$firstJobStartedAt): void {
        if ($firstJobStartedAt === null) {
            $firstJobStartedAt = microtime(true);
        }
    });
    $events->listen(JobProcessed::class, static function () use (&$processedJobs, &$lastJobProcessedAt): void {
        $processedJobs++;
        $lastJobProcessedAt = microtime(true);
    });
    $events->listen(JobFailed::class, static function () use (&$failedJobs): void {
        $failedJobs++;
    });
    $events->listen(JobExceptionOccurred::class, static function () use (&$exceptionCount): void {
        $exceptionCount++;
    });
    $events->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
        SqlStatementProbe::install($event->connection->getPdo());
    });
    $events->listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$finalizationSqlMs, &$finalizationUpdates): void {
        $sql = strtolower($query->sql);
        $isDistributionSuccess = str_starts_with($sql, 'update `notification_distributions`')
            && ($query->bindings[0] ?? null) === 'succeeded';
        $isAttemptSuccess = str_starts_with($sql, 'update `notification_attempts`')
            && ($query->bindings[0] ?? null) === 'completed'
            && in_array('succeeded', $query->bindings, true);

        if ($isDistributionSuccess || $isAttemptSuccess) {
            $finalizationSqlMs += (float) $query->time;
            $finalizationUpdates++;
        }
    });

    $arguments = [
        'connection' => $spec['connection'] ?? 'redis',
        '--queue' => $spec['queue'],
        '--tries' => (string) $spec['tries'],
        '--timeout' => (string) $spec['timeout'],
        '--sleep' => (string) $spec['sleep'],
        '--memory' => (string) $spec['memory'],
    ];

    if ($spec['stop_when_empty'] === true) {
        $arguments['--stop-when-empty'] = true;
    }

    $exitCode = (int) Artisan::call('queue:work', $arguments);
} catch (Throwable $exception) {
    $errorClass = basename(str_replace('\\', '/', $exception::class));
    $exitCode = 1;
}

try {
    $output = json_encode([
        'exit_code' => $exitCode,
        'processed_jobs' => $processedJobs,
        'failed_jobs' => $failedJobs,
        'exception_count' => $exceptionCount,
        'peak_memory_bytes' => memory_get_peak_usage(true),
        'error_class' => $errorClass,
        'probe_errors' => SqlStatementProbe::snapshot(),
        'probe_error_count' => count(SqlStatementProbe::snapshot()),
        'first_job_started_at' => $firstJobStartedAt,
        'last_job_processed_at' => $lastJobProcessedAt,
        'finalization_sql_ms' => round($finalizationSqlMs, 3),
        'finalization_updates' => $finalizationUpdates,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    $output = '{"exit_code":1,"processed_jobs":0,"failed_jobs":0,"exception_count":0,"peak_memory_bytes":0,"error_class":"serialization_error"}';
    $exitCode = 1;
}

fwrite(STDOUT, $output.PHP_EOL);

exit($exitCode);
