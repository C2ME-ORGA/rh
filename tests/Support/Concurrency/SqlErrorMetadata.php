<?php

namespace Tests\Support\Concurrency;

use PDOException;
use Throwable;

/**
 * Normalise les erreurs SQL observées par les workers sans exposer de message
 * brut, de binding, de payload ou de secret.
 */
final class SqlErrorMetadata
{
    public const string CATEGORY_DEADLOCK = 'deadlock';

    public const string CATEGORY_LOCK_WAIT_TIMEOUT = 'lock_wait_timeout';

    public const string CATEGORY_UNIQUE_CONSTRAINT_VIOLATION = 'unique_constraint_violation';

    public const string CATEGORY_CONNECTION_LOST = 'connection_lost';

    public const string CATEGORY_SQL_ERROR_DURING_TRANSACTION = 'sql_error_during_transaction';

    public const string CATEGORY_ERROR_DURING_COMMIT = 'error_during_commit';

    public const string CATEGORY_ERROR_AFTER_COMMIT_UNKNOWN = 'error_after_commit_unknown';

    public const string CATEGORY_UNKNOWN = 'unknown';

    /**
     * @param  list<array<string, mixed>>  $probeErrors
     * @return list<array<string, mixed>>
     */
    public static function resolve(
        Throwable $exception,
        array $probeErrors = [],
        string $stage = 'query',
    ): array {
        $resolved = [];
        $fromException = self::fromThrowable($exception, $stage);

        if ($fromException !== null) {
            $resolved[] = $fromException;
        }

        foreach ($probeErrors as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $metadata = self::fromCodes(
                sqlstate: is_string($entry['sqlstate'] ?? null) ? $entry['sqlstate'] : null,
                nativeCode: is_int($entry['native_code'] ?? null) ? $entry['native_code'] : null,
                driverCode: is_string($entry['driver_code'] ?? null) ? $entry['driver_code'] : null,
                exceptionClass: 'PDOException',
                source: 'pdo_statement_probe',
                stage: $stage,
            );

            if ($metadata !== null) {
                $resolved[] = $metadata;
            }
        }

        return self::deduplicate($resolved);
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @return array<string, mixed>|null
     */
    public static function primary(array $errors): ?array
    {
        if ($errors === []) {
            return null;
        }

        usort(
            $errors,
            static fn (array $left, array $right): int => self::priority($left) <=> self::priority($right),
        );

        return $errors[0];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function fromThrowable(Throwable $exception, string $stage): ?array
    {
        $outerClass = basename(str_replace('\\', '/', $exception::class));

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof PDOException) {
                continue;
            }

            $errorInfo = is_array($current->errorInfo) ? $current->errorInfo : [];
            $driverCode = $current->getCode();

            $metadata = self::fromCodes(
                sqlstate: isset($errorInfo[0]) && is_string($errorInfo[0]) && $errorInfo[0] !== ''
                    ? $errorInfo[0]
                    : (is_string($driverCode) && preg_match('/^[0-9A-Z]{5}$/D', (string) $driverCode) === 1
                        ? (string) $driverCode
                        : null),
                nativeCode: isset($errorInfo[1]) && is_numeric($errorInfo[1])
                    ? (int) $errorInfo[1]
                    : (is_int($driverCode)
                        ? $driverCode
                        : (is_string($driverCode) && ctype_digit($driverCode) ? (int) $driverCode : null)),
                driverCode: is_scalar($driverCode) ? (string) $driverCode : null,
                exceptionClass: $outerClass,
                source: 'exception',
                stage: $stage,
            );

            if ($metadata !== null && $metadata['category'] !== self::CATEGORY_UNKNOWN) {
                return $metadata;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function fromCodes(
        ?string $sqlstate,
        ?int $nativeCode,
        ?string $driverCode,
        string $exceptionClass,
        string $source,
        string $stage,
    ): ?array {
        $cause = self::cause($sqlstate, $nativeCode);
        $sqlKind = self::sqlKind($cause, $nativeCode);

        if ($sqlstate === null && $nativeCode === null && $driverCode === null) {
            return null;
        }

        $category = match (true) {
            $stage === 'after_commit' => self::CATEGORY_ERROR_AFTER_COMMIT_UNKNOWN,
            $stage === 'commit' => self::CATEGORY_ERROR_DURING_COMMIT,
            $cause === self::CATEGORY_DEADLOCK => self::CATEGORY_DEADLOCK,
            $cause === self::CATEGORY_LOCK_WAIT_TIMEOUT => self::CATEGORY_LOCK_WAIT_TIMEOUT,
            $cause === self::CATEGORY_UNIQUE_CONSTRAINT_VIOLATION => self::CATEGORY_UNIQUE_CONSTRAINT_VIOLATION,
            $cause === self::CATEGORY_CONNECTION_LOST => self::CATEGORY_CONNECTION_LOST,
            $cause === self::CATEGORY_SQL_ERROR_DURING_TRANSACTION => self::CATEGORY_SQL_ERROR_DURING_TRANSACTION,
            default => self::CATEGORY_UNKNOWN,
        };

        return [
            'category' => $category,
            'cause' => $cause,
            'sql_kind' => $sqlKind,
            'sqlstate' => $sqlstate,
            'native_code' => $nativeCode,
            'driver_code' => $driverCode,
            'stage' => $stage,
            'message' => self::safeMessage($category, $sqlKind),
            'exception_class' => $exceptionClass,
            'source' => $source,
        ];
    }

    private static function cause(?string $sqlstate, ?int $nativeCode): string
    {
        if ($nativeCode === 1213 || $sqlstate === '40001') {
            return self::CATEGORY_DEADLOCK;
        }

        if ($nativeCode === 1205) {
            return self::CATEGORY_LOCK_WAIT_TIMEOUT;
        }

        if ($nativeCode === 1062) {
            return self::CATEGORY_UNIQUE_CONSTRAINT_VIOLATION;
        }

        if (
            in_array($nativeCode, [2002, 2003, 2006, 2013, 2055], true)
            || ($sqlstate !== null && str_starts_with($sqlstate, '08'))
        ) {
            return self::CATEGORY_CONNECTION_LOST;
        }

        if ($nativeCode !== null || $sqlstate !== null) {
            return self::CATEGORY_SQL_ERROR_DURING_TRANSACTION;
        }

        return self::CATEGORY_UNKNOWN;
    }

    private static function sqlKind(string $cause, ?int $nativeCode): string
    {
        if ($cause !== self::CATEGORY_SQL_ERROR_DURING_TRANSACTION) {
            return $cause;
        }

        return match ($nativeCode) {
            1406 => 'data_too_long',
            1452 => 'foreign_key_violation',
            1048 => 'not_null_violation',
            1049 => 'unknown_database',
            default => 'sql_error',
        };
    }

    private static function safeMessage(string $category, string $sqlKind): string
    {
        return match ($category) {
            self::CATEGORY_DEADLOCK => 'SQL deadlock detected by the engine.',
            self::CATEGORY_LOCK_WAIT_TIMEOUT => 'Lock wait timeout exceeded.',
            self::CATEGORY_UNIQUE_CONSTRAINT_VIOLATION => 'Unique constraint violation.',
            self::CATEGORY_CONNECTION_LOST => 'SQL connection lost.',
            self::CATEGORY_SQL_ERROR_DURING_TRANSACTION => 'SQL error during transaction.',
            self::CATEGORY_ERROR_DURING_COMMIT => 'SQL error during commit.',
            self::CATEGORY_ERROR_AFTER_COMMIT_UNKNOWN => 'Commit outcome is unknown.',
            default => 'Unknown SQL error.',
        };
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function priority(array $metadata): int
    {
        return match ($metadata['category'] ?? null) {
            self::CATEGORY_DEADLOCK => 0,
            self::CATEGORY_LOCK_WAIT_TIMEOUT => 1,
            self::CATEGORY_UNIQUE_CONSTRAINT_VIOLATION => 2,
            self::CATEGORY_CONNECTION_LOST, self::CATEGORY_ERROR_DURING_COMMIT => 3,
            self::CATEGORY_SQL_ERROR_DURING_TRANSACTION => 4,
            self::CATEGORY_ERROR_AFTER_COMMIT_UNKNOWN => 5,
            default => 6,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @return list<array<string, mixed>>
     */
    private static function deduplicate(array $errors): array
    {
        $seen = [];
        $unique = [];

        foreach ($errors as $error) {
            $key = implode('|', [
                (string) ($error['category'] ?? ''),
                (string) ($error['cause'] ?? ''),
                (string) ($error['sqlstate'] ?? ''),
                (string) ($error['native_code'] ?? ''),
                (string) ($error['stage'] ?? ''),
            ]);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $error;
        }

        return $unique;
    }
}
