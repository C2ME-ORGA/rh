<?php

declare(strict_types=1);

use Tests\Support\Process\ProtectedProcessInput;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$payloadPath = $argv[1] ?? '';
$distributionId = $argv[2] ?? '';
$notificationId = $argv[3] ?? '';
$weightTable = $argv[4] ?? '';

try {
    $config = ProtectedProcessInput::readAndConsume((string) $payloadPath);

    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            (string) ($config['host'] ?? ''),
            (string) ($config['port'] ?? ''),
            (string) ($config['database'] ?? ''),
        ),
        (string) ($config['username'] ?? ''),
        (string) ($config['password'] ?? ''),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ],
    );
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');

    try {
        $pdo->beginTransaction();
        $target = $pdo->prepare('SELECT id FROM notifications WHERE id = ? FOR UPDATE');
        $target->execute([$notificationId]);
        $target->fetch();

        $insertWeight = $pdo->prepare(sprintf('INSERT INTO %s (id) VALUES (?)', $weightTable));

        for ($index = 1; $index <= 500; $index++) {
            $insertWeight->execute([$index]);
        }

        echo "LOCKED\n";

        if (! fflush(STDOUT)) {
            throw new RuntimeException('Unable to flush blocker output.');
        }

        $lockDistribution = $pdo->prepare('SELECT id FROM notification_distributions WHERE id = ? FOR UPDATE');
        $lockDistribution->execute([$distributionId]);
        $lockDistribution->fetch();
        $pdo->commit();

        echo "CHILD_ACQUIRED_AFTER_PARENT_ROLLBACK\n";
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $errorInfo = $exception instanceof PDOException ? ($exception->errorInfo ?? []) : [];

        echo json_encode([
            'child_error' => $exception::class,
            'sqlstate' => $errorInfo[0] ?? null,
            'native_code' => $errorInfo[1] ?? null,
        ]), PHP_EOL;
    }
} catch (Throwable $exception) {
    echo json_encode([
        'child_error' => $exception::class,
        'sqlstate' => null,
        'native_code' => null,
    ]), PHP_EOL;
}
