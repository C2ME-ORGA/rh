<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\Support\SqlIntegration\SqlServerGuard;

class SqlEnvironmentTest extends SqlIntegrationTestCase
{
    public function test_php_extension_and_pdo_connection_use_the_real_mysql_driver(): void
    {
        $extensionLoaded = extension_loaded('pdo_mysql');
        $availableDrivers = PDO::getAvailableDrivers();
        $pdo = DB::connection()->getPdo();

        $this->assertTrue($extensionLoaded, 'L’extension PHP pdo_mysql doit être chargée.');
        $this->assertContains('mysql', $availableDrivers, 'Le driver PDO mysql doit être disponible.');
        $this->assertSame('mysql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->assertSame('testing', app()->environment());
    }

    public function test_configured_connection_matches_expected_engine_version_and_isolated_database(): void
    {
        $identity = SqlServerGuard::parseServerVersion($this->sqlServerRawVersion);

        $this->assertSame($this->sqlGuard->expectedEngine(), config('database.default'));
        $this->assertSame($this->sqlGuard->expectedEngine(), DB::connection()->getDriverName());
        $this->assertSame($this->sqlGuard->expectedEngine(), $this->sqlServerEngine);
        $this->assertSame($this->sqlGuard->expectedEngine(), $identity['engine']);
        $this->assertSame($this->sqlGuard->expectedVersion(), $this->sqlServerVersion);
        $this->assertSame($this->sqlGuard->expectedVersion(), $identity['version']);
        $this->assertSame(SqlServerGuard::EXPECTED_DATABASE, DB::connection()->getDatabaseName());
        $this->assertSame(
            SqlServerGuard::EXPECTED_DATABASE,
            DB::selectOne('SELECT DATABASE() AS database_name')->database_name,
        );
    }

    public function test_server_version_detection_distinguishes_mysql_and_mariadb_and_rejects_invalid_versions(): void
    {
        $this->assertSame(
            ['engine' => 'mysql', 'version' => '8.4'],
            SqlServerGuard::parseServerVersion('8.4.4'),
        );
        $this->assertSame(
            ['engine' => 'mariadb', 'version' => '11.4'],
            SqlServerGuard::parseServerVersion('11.4.5-MariaDB'),
        );
        $this->assertSame(
            ['engine' => 'mariadb', 'version' => '10.11'],
            SqlServerGuard::parseServerVersion('5.5.5-10.11.6-MariaDB'),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Version du serveur SQL illisible');

        SqlServerGuard::parseServerVersion('version inconnue');
    }

    public function test_guard_rejects_unsupported_targets_and_non_dedicated_databases(): void
    {
        try {
            new SqlServerGuard('mysql', '8.0');
            $this->fail('Une version non prise en charge doit être refusée.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('non prise en charge', $exception->getMessage());
        }

        try {
            new SqlServerGuard('sqlite', '3');
            $this->fail('Un moteur non pris en charge doit être refusé.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('non prise en charge', $exception->getMessage());
        }

        $guard = new SqlServerGuard('mysql', '8.4');

        try {
            $guard->assertConfiguration('mysql', 'mysql', 'rh_c2me');
            $this->fail('Une base non dédiée aux tests doit être refusée.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Base de test SQL refusée', $exception->getMessage());
        }
    }
}
