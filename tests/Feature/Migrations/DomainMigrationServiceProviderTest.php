<?php

namespace Tests\Feature\Migrations;

use App\Providers\DomainMigrationServiceProvider;
use App\Support\Migrations\DomainMigrationDiscovery;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DomainMigrationServiceProviderTest extends TestCase
{
    private function fixtureDomainsPath(string $path = 'Multiple'): string
    {
        return base_path('tests/Fixtures/MigrationDomains'.DIRECTORY_SEPARATOR.$path);
    }

    private function normalizedPath(string $path): string
    {
        $realPath = realpath($path);

        $this->assertNotFalse($realPath, "Fixture path does not exist: {$path}");

        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realPath);
    }

    private function fixtureProvider(string $fixturePath = 'Multiple'): DomainMigrationServiceProvider
    {
        $domainsPath = $this->fixtureDomainsPath($fixturePath);

        return new class($this->app, $domainsPath) extends DomainMigrationServiceProvider
        {
            public function __construct(
                $app,
                private string $fixtureDomainsPath,
            ) {
                parent::__construct($app);
            }

            protected function domainsPath(): string
            {
                return $this->fixtureDomainsPath;
            }
        };
    }

    private function useIsolatedSqliteMemoryConnection(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        DB::purge('sqlite');

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_domain_migration_provider_is_registered_once_in_the_application(): void
    {
        $configuredProviders = require base_path('bootstrap/providers.php');
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        $this->assertSame(
            1,
            count(array_keys($configuredProviders, DomainMigrationServiceProvider::class, true)),
        );
        $this->assertContains(DomainMigrationServiceProvider::class, $loadedProviders);
        $this->assertSame(
            1,
            count(array_keys($loadedProviders, DomainMigrationServiceProvider::class, true)),
        );
    }

    public function test_provider_registers_no_domain_paths_when_no_domain_has_migrations(): void
    {
        $expectedPaths = app(DomainMigrationDiscovery::class)->paths(app_path('Domains'));
        $registeredPaths = app(Migrator::class)->paths();

        $this->assertSame($expectedPaths, $registeredPaths);
        $this->assertSame(array_values(array_unique($registeredPaths)), array_values($registeredPaths));
    }

    public function test_provider_registers_fixture_domain_migration_paths(): void
    {
        $this->app->register($this->fixtureProvider());

        $registeredPaths = app(Migrator::class)->paths();

        $this->assertContains(
            $this->normalizedPath($this->fixtureDomainsPath('Multiple/DomainA/Database/Migrations')),
            $registeredPaths,
        );
        $this->assertContains(
            $this->normalizedPath($this->fixtureDomainsPath('Multiple/DomainB/Database/Migrations')),
            $registeredPaths,
        );
        $this->assertSame(array_values(array_unique($registeredPaths)), array_values($registeredPaths));
    }

    public function test_provider_does_not_register_duplicate_paths(): void
    {
        $provider = $this->fixtureProvider();

        $basePathCount = count(app(Migrator::class)->paths());

        $this->app->register($provider);
        $this->app->register($provider, force: true);

        $registeredPaths = app(Migrator::class)->paths();

        $this->assertSame(array_values(array_unique($registeredPaths)), array_values($registeredPaths));
        $this->assertCount($basePathCount + 2, $registeredPaths);
    }

    public function test_migrate_status_uses_registered_domain_paths_and_keeps_central_migrations(): void
    {
        $this->useIsolatedSqliteMemoryConnection();
        $this->app->register($this->fixtureProvider());

        $this->assertSame(0, Artisan::call('migrate:install', ['--database' => 'sqlite']));
        $this->assertSame(0, Artisan::call('migrate:status', ['--database' => 'sqlite']));

        $output = Artisan::output();

        $this->assertStringContainsString('0001_01_01_000000_create_users_table', $output);
        $this->assertStringContainsString('0001_01_01_000001_create_cache_table', $output);
        $this->assertStringContainsString('0001_01_01_000002_create_jobs_table', $output);
        $this->assertStringContainsString('2026_01_01_000000_create_domain_a_fixture_records_table', $output);
        $this->assertStringContainsString('2026_01_01_000001_create_domain_b_fixture_records_table', $output);
        $this->assertStringNotContainsString('2026_01_01_000002_create_only_domain_fixture_records_table', $output);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_domain_migrations_run_on_isolated_sqlite_memory_database(): void
    {
        $this->useIsolatedSqliteMemoryConnection();
        $this->app->register($this->fixtureProvider());

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--force' => true,
        ]));

        $schema = Schema::connection('sqlite');

        $this->assertTrue($schema->hasTable('users'));
        $this->assertTrue($schema->hasTable('cache'));
        $this->assertTrue($schema->hasTable('jobs'));
        $this->assertTrue($schema->hasTable('domain_a_fixture_records'));
        $this->assertTrue($schema->hasTable('domain_b_fixture_records'));
        $this->assertFalse($schema->hasTable('only_domain_fixture_records'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }
}
