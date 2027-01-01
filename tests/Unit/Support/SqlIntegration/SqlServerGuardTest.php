<?php

namespace Tests\Unit\Support\SqlIntegration;

use Illuminate\Database\MySqlConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\SqlIntegration\FakeAuthorizationPdo;
use Tests\Support\SqlIntegration\SqlServerGuard;
use Tests\Support\SqlIntegration\SqlTestAuthorization;
use Tests\Support\SqlIntegration\SqlTestDatabaseResetter;

final class SqlServerGuardTest extends TestCase
{
    private const string TOKEN = 'local-test-token-4f2a9c';

    private const string CI_TOKEN = 'rc246-ci-123456-1-mysql-8.4';

    public function test_explicitly_authorized_mysql_instance_is_accepted(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo('mysql', '8.4.13'));

        $this->assertSame('mysql', $identity['engine']);
        $this->assertSame('8.4', $identity['version']);
        $this->assertSame('rh_c2me_test', $identity['database']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $identity['server_fingerprint']);

        $verified = $guard->verifyPdo($this->pdo(
            'mysql',
            '8.4.13',
            markerRow: $this->marker(self::TOKEN, $identity),
        ));

        $this->assertSame($identity, $verified);
    }

    public function test_explicitly_authorized_mariadb_instance_is_accepted(): void
    {
        $guard = new SqlServerGuard('mariadb', '11.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo(
            'mariadb',
            '11.4.14-MariaDB-ubu2404',
            serverIdentity: 7,
        ));

        $this->assertSame('mariadb', $identity['engine']);
        $this->assertSame('11.4', $identity['version']);

        $verified = $guard->verifyPdo($this->pdo(
            'mariadb',
            '11.4.14-MariaDB-ubu2404',
            markerRow: $this->marker(self::TOKEN, $identity),
            serverIdentity: 7,
        ));

        $this->assertSame($identity, $verified);
    }

    public function test_missing_or_invalid_authorization_token_is_rejected(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());
        $marker = $this->marker(self::TOKEN, $identity);

        foreach ([null, '', 'short', 'jeton avec espaces'] as $invalidToken) {
            try {
                (new SqlServerGuard('mysql', '8.4', $invalidToken))
                    ->verifyPdo($this->pdo(markerRow: $marker));
                $this->fail('Un jeton absent ou invalide doit être refusé.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Jeton d’autorisation SQL de test', $exception->getMessage());
            }
        }
    }

    public function test_unmarked_or_mismatched_instance_is_rejected(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());
        $validMarker = $this->marker(self::TOKEN, $identity);

        $cases = [
            false,
            [],
            array_merge($validMarker, ['token_hash' => SqlTestAuthorization::tokenHash('another-token-123456')]),
            array_merge($validMarker, ['server_fingerprint' => str_repeat('f', 64)]),
            array_merge($validMarker, ['engine' => 'mariadb']),
            array_merge($validMarker, ['version' => '11.4']),
        ];

        foreach ($cases as $markerRow) {
            try {
                $guard->verifyPdo($this->pdo(markerRow: $markerRow));
                $this->fail('Une instance sans autorisation explicite valide doit être refusée.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('non autorisée', $exception->getMessage());
            }
        }

        try {
            $guard->verifyPdo($this->pdo(failMarkerQuery: true));
            $this->fail('Une autorisation illisible doit être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('non autorisée', $exception->getMessage());
        }
    }

    public function test_wrong_database_engine_or_version_is_rejected(): void
    {
        $mysqlGuard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $mariaGuard = new SqlServerGuard('mariadb', '11.4', self::TOKEN);

        foreach ([
            [$mysqlGuard, $this->pdo(database: 'rh_c2me'), 'Base de test SQL active refusée'],
            [$mysqlGuard, $this->pdo(rawVersion: '11.4.14-MariaDB'), 'Moteur SQL inattendu'],
            [$mysqlGuard, $this->pdo(rawVersion: '8.0.36'), 'Version SQL inattendue'],
            [$mariaGuard, $this->pdo('mariadb', '10.11.6-MariaDB', serverIdentity: 7), 'Version SQL inattendue'],
        ] as [$guard, $pdo, $expectedMessage]) {
            try {
                $guard->inspectPdo($pdo);
                $this->fail('Une cible SQL incorrecte doit être refusée.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($expectedMessage, $exception->getMessage());
            }
        }
    }

    public function test_identity_impossible_to_verify_is_rejected(): void
    {
        $mysqlGuard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $mariaGuard = new SqlServerGuard('mariadb', '11.4', self::TOKEN);

        $cases = [
            [$mysqlGuard, $this->pdo(hostname: '')],
            [$mysqlGuard, $this->pdo(port: 0)],
            [$mysqlGuard, $this->pdo(serverIdentity: 'not-a-uuid')],
            [$mysqlGuard, $this->pdo(failIdentityQuery: true)],
            [$mariaGuard, $this->pdo('mariadb', '11.4.14-MariaDB', serverIdentity: 'not-numeric')],
            [$mariaGuard, $this->pdo('mariadb', '11.4.14-MariaDB', serverIdentity: 7, failIdentityQuery: true)],
        ];

        foreach ($cases as [$guard, $pdo]) {
            try {
                $guard->inspectPdo($pdo);
                $this->fail('Une identité SQL non démontrable doit être refusée.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Identité du serveur SQL impossible à vérifier', $exception->getMessage());
            }
        }
    }

    public function test_reset_is_refused_before_migrate_fresh_when_protection_fails(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $pdo = $this->pdo();
        $connection = $this->connection($pdo);
        $resetter = new SqlTestDatabaseResetter($guard);
        $resetCalled = false;

        try {
            $resetter->reset(
                $connection,
                function () use (&$resetCalled): void {
                    $resetCalled = true;
                },
            );
            $this->fail('La remise à zéro doit être refusée sans autorisation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('non autorisée', $exception->getMessage());
        }

        $this->assertFalse($resetCalled);
        $this->assertSame([], $pdo->executed);
    }

    public function test_authorized_reset_restores_marker_without_writing_raw_token(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());
        $pdo = $this->pdo(markerRow: $this->marker(self::TOKEN, $identity));
        $connection = $this->connection($pdo);
        $resetter = new SqlTestDatabaseResetter($guard);
        $resetCalled = false;

        $resetter->reset(
            $connection,
            function () use (&$resetCalled, $connection, $pdo): void {
                $resetCalled = true;
                $this->assertSame($pdo, $connection->getPdo());
            },
        );

        $this->assertTrue($resetCalled);
        $this->assertCount(2, $pdo->executed);
        $this->assertStringContainsString(SqlTestAuthorization::TABLE, $pdo->executed[0]);
        $this->assertStringContainsString(SqlTestAuthorization::tokenHash(self::TOKEN), $pdo->executed[1]);
        $this->assertStringContainsString($identity['server_fingerprint'], $pdo->executed[1]);
        $this->assertStringNotContainsString(self::TOKEN, implode("\n", $pdo->executed));
    }

    public function test_reset_does_not_restore_marker_when_migration_fails(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());
        $pdo = $this->pdo(markerRow: $this->marker(self::TOKEN, $identity));
        $connection = $this->connection($pdo);
        $resetter = new SqlTestDatabaseResetter($guard);

        try {
            $resetter->reset(
                $connection,
                static function (): void {
                    throw new RuntimeException('Échec de migration simulé.');
                },
            );
            $this->fail('L’erreur de migration doit être propagée.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Échec de migration simulé.', $exception->getMessage());
        }

        $this->assertSame([], $pdo->executed);
    }

    public function test_reconnect_requires_the_same_server_instance(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());

        $sameInstancePdo = $this->pdo();
        $sameInstanceGuard = new SqlServerGuard(
            'mysql',
            '8.4',
            self::TOKEN,
            static fn (): FakeAuthorizationPdo => $sameInstancePdo,
        );

        $this->assertSame(
            $sameInstancePdo,
            $sameInstanceGuard->reconnectVerifiedInstance($identity['server_fingerprint']),
        );

        $otherInstanceGuard = new SqlServerGuard(
            'mysql',
            '8.4',
            self::TOKEN,
            fn (): FakeAuthorizationPdo => $this->pdo(
                serverIdentity: '22222222-2222-4222-8222-222222222222',
            ),
        );

        try {
            $otherInstanceGuard->reconnectVerifiedInstance($identity['server_fingerprint']);
            $this->fail('Une reconnexion vers une autre instance doit être refusée.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Instance SQL de test modifiée', $exception->getMessage());
        }
    }

    public function test_reset_refuses_reconnection_to_another_instance_before_destructive_operation(): void
    {
        $identity = (new SqlServerGuard('mysql', '8.4', self::TOKEN))->inspectPdo($this->pdo());
        $pdo = $this->pdo(markerRow: $this->marker(self::TOKEN, $identity));
        $otherInstancePdo = $this->pdo(
            serverIdentity: '22222222-2222-4222-8222-222222222222',
        );
        $guard = new SqlServerGuard(
            'mysql',
            '8.4',
            self::TOKEN,
            static fn (): FakeAuthorizationPdo => $otherInstancePdo,
        );
        $connection = $this->connection($pdo);
        $resetter = new SqlTestDatabaseResetter($guard);
        $afterReconnect = false;

        try {
            $resetter->reset(
                $connection,
                function () use ($connection, &$afterReconnect): void {
                    $connection->disconnect();
                    $connection->reconnect();
                    $afterReconnect = true;
                },
            );
            $this->fail('Le changement d’instance pendant la migration doit être refusé.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Instance SQL de test modifiée', $exception->getMessage());
        }

        $this->assertFalse($afterReconnect);
        $this->assertSame([], $pdo->executed);
        $this->assertSame([], $otherInstancePdo->executed);
    }

    public function test_reset_refuses_connection_swapped_before_destructive_operation(): void
    {
        $identity = (new SqlServerGuard('mysql', '8.4', self::TOKEN))->inspectPdo($this->pdo());
        $pdo = $this->pdo(markerRow: $this->marker(self::TOKEN, $identity));
        $otherInstancePdo = $this->pdo(
            serverIdentity: '22222222-2222-4222-8222-222222222222',
            markerRow: $this->marker(self::TOKEN, $identity, [
                'server_fingerprint' => hash('sha256', 'other'),
            ]),
        );
        $connection = new class($pdo, 'rh_c2me_test', '', ['name' => 'mysql', 'driver' => 'mysql']) extends MySqlConnection
        {
            public ?PDO $nextPdo = null;

            private int $calls = 0;

            public function getPdo()
            {
                $this->calls++;

                if ($this->calls >= 2 && $this->nextPdo instanceof PDO) {
                    return $this->nextPdo;
                }

                return parent::getPdo();
            }
        };
        $connection->nextPdo = $otherInstancePdo;
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $resetter = new SqlTestDatabaseResetter($guard);
        $resetCalled = false;

        try {
            $resetter->reset(
                $connection,
                function () use (&$resetCalled): void {
                    $resetCalled = true;
                },
            );
            $this->fail('Un changement de connexion avant la remise à zéro doit être refusé.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Connexion SQL modifiée', $exception->getMessage());
        }

        $this->assertFalse($resetCalled);
        $this->assertSame([], $pdo->executed);
        $this->assertSame([], $otherInstancePdo->executed);
    }

    public function test_reset_allows_reconnection_to_same_instance_and_restores_marker(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());
        $initialPdo = $this->pdo(markerRow: $this->marker(self::TOKEN, $identity));
        $reconnectedPdo = $this->pdo();
        $guarded = new SqlServerGuard(
            'mysql',
            '8.4',
            self::TOKEN,
            static fn (): FakeAuthorizationPdo => $reconnectedPdo,
        );
        $connection = $this->connection($initialPdo);
        $resetter = new SqlTestDatabaseResetter($guarded);
        $resetCalled = false;

        $resetter->reset(
            $connection,
            function () use ($connection, &$resetCalled, $reconnectedPdo): void {
                $resetCalled = true;
                $connection->disconnect();
                $connection->reconnect();
                $this->assertSame($reconnectedPdo, $connection->getPdo());
            },
        );

        $this->assertTrue($resetCalled);
        $this->assertCount(2, $reconnectedPdo->executed);
        $this->assertStringContainsString(SqlTestAuthorization::tokenHash(self::TOKEN), $reconnectedPdo->executed[1]);
        $this->assertStringContainsString($identity['server_fingerprint'], $reconnectedPdo->executed[1]);
        $this->assertStringNotContainsString(self::TOKEN, implode("\n", $reconnectedPdo->executed));
        $this->assertSame([], $initialPdo->executed);
    }

    public function test_restore_authorization_after_reset_refuses_a_changed_instance(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $identity = $guard->inspectPdo($this->pdo());
        $otherInstancePdo = $this->pdo(
            serverIdentity: '22222222-2222-4222-8222-222222222222',
        );

        try {
            $guard->restoreAuthorizationAfterReset($otherInstancePdo, $identity['server_fingerprint']);
            $this->fail('Le marqueur ne doit pas être écrit sur une autre instance.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Instance SQL de test modifiée', $exception->getMessage());
        }

        $this->assertSame([], $otherInstancePdo->executed);
    }

    public function test_explicit_authorization_command_writes_a_server_bound_marker(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::TOKEN);
        $pdo = $this->pdo();
        $identity = $guard->authorizePdo($pdo);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $identity['server_fingerprint']);
        $this->assertCount(2, $pdo->executed);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `'.SqlTestAuthorization::TABLE.'`', $pdo->executed[0]);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $pdo->executed[1]);
        $this->assertStringContainsString(SqlTestAuthorization::tokenHash(self::TOKEN), $pdo->executed[1]);
        $this->assertStringContainsString($identity['server_fingerprint'], $pdo->executed[1]);
        $this->assertStringNotContainsString(self::TOKEN, implode("\n", $pdo->executed));
    }

    public function test_ci_style_long_token_is_supported_without_fixed_host_or_container_dependency(): void
    {
        $guard = new SqlServerGuard('mysql', '8.4', self::CI_TOKEN);
        $identity = $guard->inspectPdo($this->pdo(hostname: 'database', port: 3306));

        $verified = $guard->verifyPdo($this->pdo(
            hostname: 'database',
            port: 3306,
            markerRow: $this->marker(self::CI_TOKEN, $identity),
        ));

        $this->assertSame($identity['server_fingerprint'], $verified['server_fingerprint']);
    }

    public function test_from_environment_reads_the_explicit_token_and_fails_closed_when_it_is_missing(): void
    {
        $keys = [
            'SQL_INTEGRATION_ENGINE',
            'SQL_INTEGRATION_VERSION',
            SqlTestAuthorization::TOKEN_ENV,
        ];
        $previous = [];

        foreach ($keys as $key) {
            $previous[$key] = [
                'getenv' => getenv($key),
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
            ];
        }

        try {
            putenv('SQL_INTEGRATION_ENGINE=mysql');
            putenv('SQL_INTEGRATION_VERSION=8.4');
            putenv(SqlTestAuthorization::TOKEN_ENV.'='.self::CI_TOKEN);
            unset($_ENV['SQL_INTEGRATION_ENGINE'], $_SERVER['SQL_INTEGRATION_ENGINE']);
            unset($_ENV['SQL_INTEGRATION_VERSION'], $_SERVER['SQL_INTEGRATION_VERSION']);
            unset($_ENV[SqlTestAuthorization::TOKEN_ENV], $_SERVER[SqlTestAuthorization::TOKEN_ENV]);

            $guard = SqlServerGuard::fromEnvironment();
            $identity = $guard->inspectPdo($this->pdo());
            $guard->verifyPdo($this->pdo(markerRow: $this->marker(self::CI_TOKEN, $identity)));

            putenv(SqlTestAuthorization::TOKEN_ENV);
            $withoutToken = SqlServerGuard::fromEnvironment();

            try {
                $withoutToken->verifyPdo($this->pdo(markerRow: $this->marker(self::CI_TOKEN, $identity)));
                $this->fail('L’absence de jeton dans l’environnement doit être refusée.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Jeton d’autorisation SQL de test', $exception->getMessage());
            }
        } finally {
            foreach ($previous as $key => $state) {
                if ($state['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['getenv']);
                }

                if ($state['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $state['env'];
                }

                if ($state['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $state['server'];
                }
            }
        }
    }

    private function connection(PDO $pdo): MySqlConnection
    {
        return new MySqlConnection(
            $pdo,
            'rh_c2me_test',
            '',
            ['name' => 'mysql', 'driver' => 'mysql'],
        );
    }

    private function marker(string $token, array $identity, array $overrides = []): array
    {
        return array_merge([
            'token_hash' => SqlTestAuthorization::tokenHash($token),
            'server_fingerprint' => $identity['server_fingerprint'],
            'engine' => $identity['engine'],
            'version' => $identity['version'],
        ], $overrides);
    }

    private function pdo(
        string $engine = 'mysql',
        string $rawVersion = '8.4.13',
        string $database = 'rh_c2me_test',
        mixed $markerRow = false,
        mixed $hostname = 'db-test-host',
        mixed $port = 3306,
        mixed $serverIdentity = null,
        bool $failIdentityQuery = false,
        bool $failMarkerQuery = false,
    ): FakeAuthorizationPdo {
        $serverIdentity ??= $engine === 'mysql'
            ? '11111111-1111-4111-8111-111111111111'
            : 7;

        return new FakeAuthorizationPdo(
            function (string $query) use (
                $engine,
                $rawVersion,
                $database,
                $markerRow,
                $hostname,
                $port,
                $serverIdentity,
                $failIdentityQuery,
                $failMarkerQuery,
            ): mixed {
                return match (true) {
                    $query === 'SELECT DATABASE()' => $database,
                    $query === 'SELECT VERSION()' => $rawVersion,
                    str_contains($query, '@@hostname AS server_hostname') => $failIdentityQuery
                        ? throw new RuntimeException('Requête d’identité en échec simulée.')
                        : ['server_hostname' => $hostname, 'server_port' => $port],
                    str_contains($query, '@@server_uuid AS server_identity') => $failIdentityQuery
                        ? throw new RuntimeException('Requête d’identité en échec simulée.')
                        : $serverIdentity,
                    str_contains($query, '@@server_id AS server_identity') => $failIdentityQuery
                        ? throw new RuntimeException('Requête d’identité en échec simulée.')
                        : $serverIdentity,
                    str_contains($query, 'FROM `'.SqlTestAuthorization::TABLE.'`') => $failMarkerQuery
                        ? throw new RuntimeException('Lecture du marqueur en échec simulée.')
                        : $markerRow,
                    default => throw new RuntimeException(
                        'Requête SQL factice inattendue pour '.$engine.'.',
                    ),
                };
            },
        );
    }
}
