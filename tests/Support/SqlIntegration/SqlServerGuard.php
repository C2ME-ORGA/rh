<?php

namespace Tests\Support\SqlIntegration;

use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class SqlServerGuard
{
    public const string EXPECTED_DATABASE = 'rh_c2me_test';

    /**
     * @var array<string, string>
     */
    private const array SUPPORTED_TARGETS = [
        'mysql' => '8.4',
        'mariadb' => '11.4',
    ];

    public function __construct(
        private readonly string $expectedEngine,
        private readonly string $expectedVersion,
        private readonly ?string $authorizationToken = null,
        private readonly ?Closure $connectionFactory = null,
    ) {
        if ((self::SUPPORTED_TARGETS[$expectedEngine] ?? null) !== $expectedVersion) {
            throw new InvalidArgumentException(sprintf(
                'Cible SQL d’intégration non prise en charge : %s %s.',
                $expectedEngine === '' ? '(vide)' : $expectedEngine,
                $expectedVersion === '' ? '(vide)' : $expectedVersion,
            ));
        }
    }

    public static function fromEnvironment(): self
    {
        return new self(
            strtolower(self::environmentValue('SQL_INTEGRATION_ENGINE') ?? ''),
            self::environmentValue('SQL_INTEGRATION_VERSION') ?? '',
            self::environmentValue(SqlTestAuthorization::TOKEN_ENV),
        );
    }

    public function expectedEngine(): string
    {
        return $this->expectedEngine;
    }

    public function expectedVersion(): string
    {
        return $this->expectedVersion;
    }

    public static function extensionIsAvailable(): bool
    {
        return extension_loaded('pdo_mysql')
            && in_array('mysql', PDO::getAvailableDrivers(), true);
    }

    public static function connectFromEnvironment(): PDO
    {
        if (! self::extensionIsAvailable()) {
            throw new RuntimeException(
                'L’extension PHP pdo_mysql avec le driver PDO mysql est requise pour les tests d’intégration SQL.',
            );
        }

        $database = self::environmentValue('DB_DATABASE') ?? self::EXPECTED_DATABASE;

        if ($database !== self::EXPECTED_DATABASE) {
            throw new RuntimeException(sprintf(
                'Base de test SQL refusée : %s. Seule la base dédiée %s est autorisée.',
                $database,
                self::EXPECTED_DATABASE,
            ));
        }

        $host = self::environmentValue('DB_HOST') ?? '127.0.0.1';
        $port = self::environmentValue('DB_PORT') ?? '3306';
        $username = self::environmentValue('DB_USERNAME') ?? 'rh_c2me_test';
        $password = self::environmentValue('DB_PASSWORD') ?? 'rh_c2me_test';

        if (! ctype_digit($port)) {
            throw new RuntimeException('Le port SQL de test DB_PORT doit être un entier valide.');
        }

        try {
            return new PDO(
                sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
                $username,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => 5,
                ],
            );
        } catch (PDOException $exception) {
            throw new RuntimeException(
                sprintf(
                    'Connexion SQL impossible sur %s:%s pour la base %s. Vérifiez que le serveur est démarré et que les variables DB_HOST, DB_PORT, DB_USERNAME et DB_PASSWORD sont correctes.',
                    $host,
                    $port,
                    $database,
                ),
                0,
                $exception,
            );
        }
    }

    public function assertConfiguration(string $configuredDefault, string $connectionDriver, string $databaseName): void
    {
        if ($configuredDefault !== $this->expectedEngine) {
            throw new RuntimeException(sprintf(
                'Connexion SQL par défaut incorrecte : %s attendu, %s configuré.',
                $this->expectedEngine,
                $configuredDefault,
            ));
        }

        if ($connectionDriver !== $this->expectedEngine) {
            throw new RuntimeException(sprintf(
                'Driver SQL incorrect : %s attendu, %s configuré.',
                $this->expectedEngine,
                $connectionDriver,
            ));
        }

        if ($databaseName !== self::EXPECTED_DATABASE) {
            throw new RuntimeException(sprintf(
                'Base de test SQL refusée : %s. Seule la base dédiée %s est autorisée.',
                $databaseName,
                self::EXPECTED_DATABASE,
            ));
        }
    }

    /**
     * @return array{engine: string, version: string, database: string, raw_version: string, server_fingerprint: string}
     */
    public function verifyPdo(PDO $pdo): array
    {
        $identity = $this->inspectPdo($pdo);
        $token = SqlTestAuthorization::assertValidToken($this->authorizationToken);
        SqlTestAuthorization::assertAuthorized($pdo, $token, $identity);

        return $identity;
    }

    /**
     * Associé uniquement à une commande d'autorisation explicite de l'opérateur.
     *
     * @return array{engine: string, version: string, database: string, raw_version: string, server_fingerprint: string}
     */
    public function authorizePdo(PDO $pdo): array
    {
        $identity = $this->inspectPdo($pdo);
        $token = SqlTestAuthorization::assertValidToken($this->authorizationToken);
        SqlTestAuthorization::recordAuthorization($pdo, $token, $identity);

        return $identity;
    }

    /**
     * Revalide l'autorisation sur une connexion déjà vérifiée et refuse tout
     * changement d'instance depuis l'empreinte attendue.
     *
     * @return array{engine: string, version: string, database: string, raw_version: string, server_fingerprint: string}
     */
    public function verifySameAuthorizedInstance(PDO $pdo, string $expectedFingerprint): array
    {
        $identity = $this->verifyPdo($pdo);
        $this->assertFingerprintMatches($expectedFingerprint, $identity);

        return $identity;
    }

    /**
     * Reconnexion utilisée pendant migrate:fresh : la nouvelle connexion doit
     * désigner exactement la même instance que l'instance initialement autorisée.
     */
    public function reconnectVerifiedInstance(string $expectedFingerprint): PDO
    {
        $expectedFingerprint = self::assertExpectedFingerprintFormat($expectedFingerprint);
        $factory = $this->connectionFactory ?? static fn (): PDO => self::connectFromEnvironment();

        try {
            $pdo = $factory();
        } catch (Throwable $exception) {
            throw new RuntimeException('Reconnexion SQL de test impossible ou non vérifiable.', 0, $exception);
        }

        if (! $pdo instanceof PDO) {
            throw new RuntimeException('Reconnexion SQL de test impossible ou non vérifiable.');
        }

        $identity = $this->inspectPdo($pdo);
        $this->assertFingerprintMatches($expectedFingerprint, $identity);
        SqlTestAuthorization::assertValidToken($this->authorizationToken);

        return $pdo;
    }

    /**
     * @return array{engine: string, version: string, database: string, raw_version: string, server_fingerprint: string}
     */
    public function restoreAuthorizationAfterReset(PDO $pdo, string $expectedFingerprint): array
    {
        $identity = $this->inspectPdo($pdo);
        $this->assertFingerprintMatches($expectedFingerprint, $identity);
        $token = SqlTestAuthorization::assertValidToken($this->authorizationToken);
        SqlTestAuthorization::recordAuthorization($pdo, $token, $identity);

        return $identity;
    }

    /**
     * @return array{engine: string, version: string, database: string, raw_version: string, server_fingerprint: string}
     */
    public function inspectPdo(PDO $pdo): array
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('Le driver PDO réel doit être mysql (pdo_mysql).');
        }

        $database = $pdo->query('SELECT DATABASE()')->fetchColumn();

        if ($database !== self::EXPECTED_DATABASE) {
            throw new RuntimeException(sprintf(
                'Base de test SQL active refusée : %s. Seule la base dédiée %s est autorisée.',
                is_string($database) ? $database : '(aucune)',
                self::EXPECTED_DATABASE,
            ));
        }

        $rawVersion = $pdo->query('SELECT VERSION()')->fetchColumn();

        if (! is_string($rawVersion) || trim($rawVersion) === '') {
            throw new RuntimeException('Version du serveur SQL illisible.');
        }

        $identity = self::parseServerVersion($rawVersion);

        if ($identity['engine'] !== $this->expectedEngine) {
            throw new RuntimeException(sprintf(
                'Moteur SQL inattendu : %s %s attendu, %s %s détecté (%s).',
                $this->expectedEngine,
                $this->expectedVersion,
                $identity['engine'],
                $identity['version'],
                $rawVersion,
            ));
        }

        if ($identity['version'] !== $this->expectedVersion) {
            throw new RuntimeException(sprintf(
                'Version SQL inattendue : %s %s attendu, %s %s détecté (%s).',
                $this->expectedEngine,
                $this->expectedVersion,
                $identity['engine'],
                $identity['version'],
                $rawVersion,
            ));
        }

        $rawVersion = trim($rawVersion);

        return [
            'engine' => $identity['engine'],
            'version' => $identity['version'],
            'database' => $database,
            'raw_version' => $rawVersion,
            'server_fingerprint' => $this->computeServerFingerprint($pdo, [
                'engine' => $identity['engine'],
                'version' => $identity['version'],
                'raw_version' => $rawVersion,
            ]),
        ];
    }

    /**
     * @param  array{engine: string, version: string, raw_version: string}  $identity
     */
    private function computeServerFingerprint(PDO $pdo, array $identity): string
    {
        try {
            $server = $pdo->query('SELECT @@hostname AS server_hostname, @@port AS server_port');

            if ($server === false) {
                throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
            }

            $serverRow = $server->fetch(PDO::FETCH_ASSOC);

            if (! is_array($serverRow)) {
                throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
            }

            $hostname = $serverRow['server_hostname'] ?? null;
            $port = $serverRow['server_port'] ?? null;

            if (
                ! is_string($hostname)
                || trim($hostname) === ''
                || ! is_numeric($port)
                || (int) $port < 1
                || (int) $port > 65535
            ) {
                throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
            }

            if ($identity['engine'] === 'mysql') {
                $serverIdentity = $pdo->query('SELECT @@server_uuid AS server_identity');

                if ($serverIdentity === false) {
                    throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
                }

                $serverIdentity = $serverIdentity->fetchColumn();

                if (
                    ! is_string($serverIdentity)
                    || preg_match(
                        '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D',
                        $serverIdentity,
                    ) !== 1
                ) {
                    throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
                }
            } else {
                $serverIdentity = $pdo->query('SELECT @@server_id AS server_identity');

                if ($serverIdentity === false) {
                    throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
                }

                $serverIdentity = $serverIdentity->fetchColumn();

                if (
                    (! is_int($serverIdentity) && ! is_string($serverIdentity))
                    || preg_match('/^[0-9]+$/D', (string) $serverIdentity) !== 1
                ) {
                    throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
                }
            }

            $canonicalIdentity = [
                'format' => 'rc246-sql-isolation-v1',
                'engine' => $identity['engine'],
                'version' => $identity['version'],
                'raw_version' => $identity['raw_version'],
                'hostname' => trim($hostname),
                'port' => (int) $port,
                'server_identity' => (string) $serverIdentity,
            ];

            return hash('sha256', json_encode($canonicalIdentity, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            throw new RuntimeException('Identité du serveur SQL impossible à vérifier.');
        }
    }

    /**
     * @param  array{engine: string, version: string, database: string, raw_version: string, server_fingerprint: string}  $identity
     */
    private function assertFingerprintMatches(string $expectedFingerprint, array $identity): void
    {
        $expected = self::assertExpectedFingerprintFormat($expectedFingerprint);
        $actual = $identity['server_fingerprint'] ?? null;

        if (! is_string($actual) || ! hash_equals($expected, $actual)) {
            throw new RuntimeException(
                'Instance SQL de test modifiée : l’identité du serveur ne correspond plus à l’instance autorisée.',
            );
        }
    }

    private static function assertExpectedFingerprintFormat(string $expectedFingerprint): string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $expectedFingerprint) !== 1) {
            throw new RuntimeException('Empreinte SQL attendue absente ou invalide.');
        }

        return $expectedFingerprint;
    }

    /**
     * @return array{engine: string, version: string}
     */
    public static function parseServerVersion(string $rawVersion): array
    {
        $trimmed = trim($rawVersion);
        $isMariaDb = stripos($trimmed, 'MariaDB') !== false;
        $normalized = $isMariaDb
            ? (string) preg_replace('/^5\.5\.5-/', '', $trimmed)
            : $trimmed;

        if (! preg_match('/^(\d+\.\d+)(?:\.|$)/', $normalized, $matches)) {
            throw new RuntimeException(sprintf('Version du serveur SQL illisible : %s.', $trimmed));
        }

        return [
            'engine' => $isMariaDb ? 'mariadb' : 'mysql',
            'version' => $matches[1],
        ];
    }

    private static function environmentValue(string $key): ?string
    {
        $value = getenv($key);

        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $stringValue = (string) $value;

        return $stringValue === '' ? null : $stringValue;
    }
}
