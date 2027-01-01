<?php

namespace Tests\Support\SqlIntegration;

use PDO;
use RuntimeException;
use Throwable;

final class SqlTestAuthorization
{
    public const string TOKEN_ENV = 'SQL_INTEGRATION_AUTHORIZATION_TOKEN';

    public const string TABLE = 'rc246_test_isolation_authorization';

    private const string TOKEN_CONTEXT = 'rc246-sql-test-isolation-token:v1|';

    private const string TOKEN_PATTERN = '/^[A-Za-z0-9._:-]{16,128}$/D';

    public static function assertValidToken(?string $token): string
    {
        if (! is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new RuntimeException(
                'Jeton d’autorisation SQL de test absent ou invalide (16 à 128 caractères attendus).',
            );
        }

        return $token;
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', self::TOKEN_CONTEXT.self::assertValidToken($token));
    }

    /**
     * @param  array<string, mixed>  $identity
     */
    public static function assertAuthorized(PDO $pdo, string $token, array $identity): void
    {
        $expectedHash = self::tokenHash($token);
        $fingerprint = self::identityFingerprint($identity);

        try {
            $statement = $pdo->query(sprintf(
                'SELECT `token_hash`, `server_fingerprint`, `engine`, `version` FROM `%s` WHERE `id` = 1',
                self::TABLE,
            ));
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            throw new RuntimeException(
                'Instance SQL de test non autorisée : autorisation explicite absente ou illisible.',
            );
        }

        if (
            ! is_array($row)
            || ! is_string($row['token_hash'] ?? null)
            || ! hash_equals($expectedHash, $row['token_hash'])
            || ! is_string($row['server_fingerprint'] ?? null)
            || ! hash_equals($fingerprint, $row['server_fingerprint'])
            || ($row['engine'] ?? null) !== ($identity['engine'] ?? null)
            || ($row['version'] ?? null) !== ($identity['version'] ?? null)
        ) {
            throw new RuntimeException(
                'Instance SQL de test non autorisée : autorisation explicite absente ou invalide.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $identity
     */
    public static function recordAuthorization(PDO $pdo, string $token, array $identity): void
    {
        $tokenHash = self::tokenHash($token);
        $fingerprint = self::identityFingerprint($identity);
        $engine = is_string($identity['engine'] ?? null) ? $identity['engine'] : '';
        $version = is_string($identity['version'] ?? null) ? $identity['version'] : '';

        if (
            ! in_array($engine, ['mysql', 'mariadb'], true)
            || preg_match('/^[0-9]+\.[0-9]+$/D', $version) !== 1
        ) {
            throw new RuntimeException('Identité SQL de test invalide pour l’autorisation.');
        }

        $createTable = sprintf(
            'CREATE TABLE IF NOT EXISTS `%s` ('
            .'`id` TINYINT UNSIGNED NOT NULL,'
            .'`token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,'
            .'`server_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,'
            .'`engine` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,'
            .'`version` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,'
            .'`authorized_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            .'PRIMARY KEY (`id`)'
            .') ENGINE=InnoDB',
            self::TABLE,
        );

        $writeMarker = sprintf(
            'INSERT INTO `%s` (`id`, `token_hash`, `server_fingerprint`, `engine`, `version`) '
            ."VALUES (1, '%s', '%s', '%s', '%s') "
            .'ON DUPLICATE KEY UPDATE '
            ."`token_hash` = '%s', `server_fingerprint` = '%s', `engine` = '%s', `version` = '%s', "
            .'`authorized_at` = CURRENT_TIMESTAMP',
            self::TABLE,
            $tokenHash,
            $fingerprint,
            $engine,
            $version,
            $tokenHash,
            $fingerprint,
            $engine,
            $version,
        );

        try {
            if ($pdo->exec($createTable) === false || $pdo->exec($writeMarker) === false) {
                throw new RuntimeException('Écriture de l’autorisation SQL de test impossible.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Écriture de l’autorisation SQL de test impossible.');
        }
    }

    /**
     * @param  array<string, mixed>  $identity
     */
    private static function identityFingerprint(array $identity): string
    {
        $fingerprint = $identity['server_fingerprint'] ?? null;

        if (! is_string($fingerprint) || preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) {
            throw new RuntimeException('Empreinte de l’instance SQL de test absente ou invalide.');
        }

        return $fingerprint;
    }
}
