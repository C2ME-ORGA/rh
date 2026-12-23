<?php

namespace App\Shared\Audit\Providers;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Database\AuditGuardedMariaDbConnection;
use App\Shared\Audit\Database\AuditGuardedMySqlConnection;
use App\Shared\Audit\Database\AuditGuardedPostgresConnection;
use App\Shared\Audit\Database\AuditGuardedSqliteConnection;
use App\Shared\Audit\Database\AuditGuardedSqlServerConnection;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Policies\AuditActivityPolicy;
use App\Shared\Audit\Services\DatabaseAuditTransactionManager;
use App\Shared\Audit\Services\SpatieActivityGuard;
use App\Shared\Audit\Services\SpatieAuditLogger;
use App\Shared\Audit\Support\AuditConfigurationGuard;
use App\Shared\Audit\Support\AuditConnectionGuard;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Audit\Support\AuditTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class AuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AuditContext::class);
        $this->app->singleton(AuditConfigurationGuard::class);
        $this->app->singleton(AuditConnectionGuard::class);
        $this->app->singleton(AuditTransactionContext::class);
        $this->app->singleton(SpatieActivityGuard::class);

        $this->registerGuardedDatabaseConnections();

        $this->app->bind(AuditLogger::class, SpatieAuditLogger::class);
        $this->app->bind(AuditTransactionManager::class, DatabaseAuditTransactionManager::class);
    }

    public function boot(): void
    {
        $this->app->make(AuditConfigurationGuard::class)->assertSafe();
        $this->app->make(SpatieActivityGuard::class)->register();

        Gate::policy(AuditActivity::class, AuditActivityPolicy::class);
    }

    /**
     * Toutes les connexions Laravel passent par un query builder qui refuse
     * les écritures directes sur activity_log (modèle Spatie, AuditActivity
     * ou DB::table). AuditActivity conserve son builder dédié plus strict.
     */
    private function registerGuardedDatabaseConnections(): void
    {
        Connection::resolverFor(
            'sqlite',
            fn ($connection, $database, $prefix, $config) => new AuditGuardedSqliteConnection(
                $connection,
                $database,
                $prefix,
                $config,
            ),
        );

        Connection::resolverFor(
            'mysql',
            fn ($connection, $database, $prefix, $config) => new AuditGuardedMySqlConnection(
                $connection,
                $database,
                $prefix,
                $config,
            ),
        );

        Connection::resolverFor(
            'mariadb',
            fn ($connection, $database, $prefix, $config) => new AuditGuardedMariaDbConnection(
                $connection,
                $database,
                $prefix,
                $config,
            ),
        );

        Connection::resolverFor(
            'pgsql',
            fn ($connection, $database, $prefix, $config) => new AuditGuardedPostgresConnection(
                $connection,
                $database,
                $prefix,
                $config,
            ),
        );

        Connection::resolverFor(
            'sqlsrv',
            fn ($connection, $database, $prefix, $config) => new AuditGuardedSqlServerConnection(
                $connection,
                $database,
                $prefix,
                $config,
            ),
        );
    }
}
