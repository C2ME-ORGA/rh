<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\SqlIntegration\SqlServerGuard;
use Tests\Support\SqlIntegration\SqlTestDatabaseResetter;
use Tests\TestCase;
use Throwable;

abstract class SqlIntegrationTestCase extends TestCase
{
    protected SqlServerGuard $sqlGuard;

    protected SqlTestDatabaseResetter $sqlDatabaseResetter;

    protected string $sqlServerEngine;

    protected string $sqlServerVersion;

    protected string $sqlServerRawVersion;

    protected function setUp(): void
    {
        parent::setUp();

        if (! app()->environment('testing')) {
            throw new RuntimeException('Les tests d’intégration SQL doivent s’exécuter avec APP_ENV=testing.');
        }

        $this->sqlGuard = SqlServerGuard::fromEnvironment();
        $this->sqlDatabaseResetter = new SqlTestDatabaseResetter($this->sqlGuard);

        $connection = DB::connection();
        $this->sqlGuard->assertConfiguration(
            (string) config('database.default'),
            $connection->getDriverName(),
            $connection->getDatabaseName(),
        );

        if (! SqlServerGuard::extensionIsAvailable()) {
            throw new RuntimeException(
                'L’extension PHP pdo_mysql avec le driver PDO mysql est requise pour les tests d’intégration SQL.',
            );
        }

        try {
            $pdo = $connection->getPdo();
        } catch (Throwable $exception) {
            throw new RuntimeException(
                sprintf(
                    'Connexion au serveur SQL impossible pour %s %s sur %s. Vérifiez que le moteur est démarré et que DB_HOST, DB_PORT, DB_USERNAME et DB_PASSWORD sont corrects.',
                    $this->sqlGuard->expectedEngine(),
                    $this->sqlGuard->expectedVersion(),
                    $connection->getDatabaseName(),
                ),
                0,
                $exception,
            );
        }

        $identity = $this->sqlGuard->verifyPdo($pdo);

        $this->sqlServerEngine = $identity['engine'];
        $this->sqlServerVersion = $identity['version'];
        $this->sqlServerRawVersion = $identity['raw_version'];
    }

    protected function freshDatabase(): void
    {
        $connection = DB::connection();

        $this->sqlDatabaseResetter->reset(
            $connection,
            function () use ($connection): void {
                $arguments = ['--force' => true];
                $name = $connection->getName();

                if (is_string($name) && $name !== '') {
                    $arguments['--database'] = $name;
                }

                $this->artisan('migrate:fresh', $arguments)->assertSuccessful();
            },
        );
    }
}
