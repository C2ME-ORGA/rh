<?php

namespace Tests\Support\Infrastructure;

final class InfrastructureEnvironment
{
    public const string REDIS_PREFIX = 'rc246-e-test-';

    public const string SQL_AUTHORIZATION_TOKEN_ENV = 'SQL_INTEGRATION_AUTHORIZATION_TOKEN';

    private const string DEFAULT_APP_KEY_BYTE = 'E';

    public static function redisHost(): string
    {
        return self::value('REDIS_HOST', '127.0.0.1');
    }

    public static function redisPort(): int
    {
        return self::integer('REDIS_PORT', 36379, 1, 65535);
    }

    public static function redisContainer(): string
    {
        return self::value('E_REDIS_CONTAINER', 'rc246-redis-e-validation');
    }

    public static function mailpitSmtpPort(): int
    {
        return self::integer('MAILPIT_SMTP_PORT', 33125, 1, 65535);
    }

    public static function mailpitHttpUrl(): string
    {
        return rtrim(self::value('MAILPIT_HTTP_URL', 'http://127.0.0.1:33126'), '/');
    }

    public static function sqlEngine(): string
    {
        return self::value('SQL_INTEGRATION_ENGINE', 'mysql');
    }

    public static function sqlVersion(): string
    {
        return self::value('SQL_INTEGRATION_VERSION', '8.4');
    }

    public static function dbHost(): string
    {
        return self::value('DB_HOST', '127.0.0.1');
    }

    public static function dbPort(): int
    {
        return self::integer('DB_PORT', 3306, 1, 65535);
    }

    public static function databaseName(): string
    {
        return 'rh_c2me_test';
    }

    public static function sqlAuthorizationToken(): string
    {
        return self::value(self::SQL_AUTHORIZATION_TOKEN_ENV, '');
    }

    public static function dbUsername(): string
    {
        return self::value('DB_USERNAME', 'rh_c2me_test');
    }

    public static function dbPassword(): string
    {
        return self::value('DB_PASSWORD', 'rh_c2me_test');
    }

    public static function testAppKey(string $byte = self::DEFAULT_APP_KEY_BYTE): string
    {
        return 'base64:'.base64_encode(str_repeat($byte, 32));
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    public static function processEnvironment(array $overrides = []): array
    {
        return array_merge([
            'APP_ENV' => 'testing',
            'APP_KEY' => self::testAppKey(),
            'APP_PREVIOUS_KEYS' => '',
            'APP_NAME' => 'RH C2ME',
            'APP_URL' => 'https://rh.test',
            'APP_DEBUG' => 'false',
            'APP_TIMEZONE' => 'Europe/Paris',
            'DB_CONNECTION' => self::sqlEngine(),
            'DB_HOST' => self::dbHost(),
            'DB_PORT' => (string) self::dbPort(),
            'DB_DATABASE' => self::databaseName(),
            'DB_USERNAME' => self::dbUsername(),
            'DB_PASSWORD' => self::dbPassword(),
            'DB_URL' => '',
            'SQL_INTEGRATION_ENGINE' => self::sqlEngine(),
            'SQL_INTEGRATION_VERSION' => self::sqlVersion(),
            self::SQL_AUTHORIZATION_TOKEN_ENV => self::sqlAuthorizationToken(),
            'QUEUE_CONNECTION' => 'redis',
            'REDIS_QUEUE' => 'notifications-e',
            'QUEUE_FAILED_DRIVER' => 'database-uuids',
            'REDIS_CLIENT' => 'phpredis',
            'REDIS_HOST' => self::redisHost(),
            'REDIS_PORT' => (string) self::redisPort(),
            'REDIS_DB' => '0',
            'REDIS_CACHE_DB' => '1',
            'REDIS_PREFIX' => self::REDIS_PREFIX,
            'CACHE_STORE' => 'array',
            'CACHE_PREFIX' => self::REDIS_PREFIX,
            'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array',
            'MAIL_SCHEME' => '',
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) self::mailpitSmtpPort(),
            'MAIL_TIMEOUT' => '10',
            'MAIL_FROM_ADDRESS' => 'notifications@example.test',
            'MAIL_FROM_NAME' => 'RH C2ME Tests',
            'AUDIT_ALERT_DEDUP_STORE' => 'array',
            'AUDIT_ALERT_MAILER' => 'array',
            'NOTIFICATIONS_SCHEDULE_ENABLED' => 'false',
        ], $overrides);
    }

    private static function value(string $name, string $default): string
    {
        $value = getenv($name);

        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return is_scalar($value) && trim((string) $value) !== ''
            ? trim((string) $value)
            : $default;
    }

    private static function integer(string $name, int $default, int $minimum, int $maximum): int
    {
        $raw = self::value($name, (string) $default);

        if (preg_match('/^[0-9]+$/D', $raw) !== 1) {
            return $default;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($value) && $value >= $minimum && $value <= $maximum ? $value : $default;
    }
}
