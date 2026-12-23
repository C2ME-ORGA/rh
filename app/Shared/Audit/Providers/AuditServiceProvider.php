<?php

namespace App\Shared\Audit\Providers;

use App\Shared\Audit\Alerts\AuditAlertDeduplicator;
use App\Shared\Audit\Alerts\AuditAlertGuard;
use App\Shared\Audit\Alerts\AuditAlertMailer;
use App\Shared\Audit\Alerts\AuditAlertRecipientResolver;
use App\Shared\Audit\Alerts\AuditAlertTester;
use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Alerts\AuditIncidentSecondaryNotifier;
use App\Shared\Audit\Backup\BackupArchiveService;
use App\Shared\Audit\Backup\BackupCipher;
use App\Shared\Audit\Backup\BackupFileCollector;
use App\Shared\Audit\Backup\BackupIndexService;
use App\Shared\Audit\Backup\BackupKeyRing;
use App\Shared\Audit\Backup\BackupManifestService;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Backup\BackupReceiptService;
use App\Shared\Audit\Backup\BackupRestoreTargetGuard;
use App\Shared\Audit\Backup\BackupSignedDocument;
use App\Shared\Audit\Backup\BackupSigner;
use App\Shared\Audit\Backup\BackupStateStore;
use App\Shared\Audit\Backup\LaravelBackupApplicationGate;
use App\Shared\Audit\Backup\NativeDatabaseDumper;
use App\Shared\Audit\Backup\NativeDatabaseRestorer;
use App\Shared\Audit\Backup\S3BackupStorage;
use App\Shared\Audit\Console\Commands\AuditAlertTestCommand;
use App\Shared\Audit\Console\Commands\AuditBackupCommand;
use App\Shared\Audit\Console\Commands\AuditBackupListCommand;
use App\Shared\Audit\Console\Commands\AuditBackupVerifyCommand;
use App\Shared\Audit\Console\Commands\AuditCheckCommand;
use App\Shared\Audit\Console\Commands\AuditFindCommand;
use App\Shared\Audit\Console\Commands\AuditIncidentsCommand;
use App\Shared\Audit\Console\Commands\AuditPostDeployCommand;
use App\Shared\Audit\Console\Commands\AuditRestoreCommand;
use App\Shared\Audit\Console\Commands\AuditStatusCommand;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Contracts\AuditPostDeployFilamentInspector;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Contracts\BackupApplicationGate;
use App\Shared\Audit\Contracts\BackupDatabaseDumper;
use App\Shared\Audit\Contracts\BackupDatabaseRestorer;
use App\Shared\Audit\Contracts\BackupStorage;
use App\Shared\Audit\Database\AuditGuardedMariaDbConnection;
use App\Shared\Audit\Database\AuditGuardedMySqlConnection;
use App\Shared\Audit\Database\AuditGuardedPostgresConnection;
use App\Shared\Audit\Database\AuditGuardedSqliteConnection;
use App\Shared\Audit\Database\AuditGuardedSqlServerConnection;
use App\Shared\Audit\Filament\AuditFilamentIncidentNotifier;
use App\Shared\Audit\Filament\AuditFilamentPostDeployInspector;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Policies\AuditActivityPolicy;
use App\Shared\Audit\Services\AuditBackupRestoreService;
use App\Shared\Audit\Services\AuditBackupService;
use App\Shared\Audit\Services\AuditBackupVerificationService;
use App\Shared\Audit\Services\AuditDiagnosticsService;
use App\Shared\Audit\Services\AuditEventReader;
use App\Shared\Audit\Services\AuditPostDeployService;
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

        $this->app->singleton(AuditAlertGuard::class);
        $this->app->singleton(AuditAlertDeduplicator::class);
        $this->app->singleton(AuditAlertRecipientResolver::class);
        $this->app->singleton(AuditAlertMailer::class);
        $this->app->singleton(AuditAlertTester::class);
        $this->app->singleton(AuditDiagnosticsService::class);
        $this->app->singleton(AuditEventReader::class);
        $this->app->singleton(AuditPostDeployService::class);
        $this->app->singleton(AuditFilamentIncidentNotifier::class);
        $this->app->singleton(AuditFilamentPostDeployInspector::class);
        $this->app->bind(AuditIncidentSecondaryNotifier::class, AuditFilamentIncidentNotifier::class);
        $this->app->bind(AuditPostDeployFilamentInspector::class, AuditFilamentPostDeployInspector::class);
        $this->app->scoped(AuditIncidentReporter::class);

        $this->app->singleton(BackupObjectLayout::class);
        $this->app->singleton(BackupKeyRing::class);
        $this->app->singleton(BackupSigner::class);
        $this->app->singleton(BackupSignedDocument::class);
        $this->app->singleton(BackupManifestService::class);
        $this->app->singleton(BackupReceiptService::class);
        $this->app->singleton(BackupIndexService::class);
        $this->app->singleton(BackupStateStore::class);
        $this->app->singleton(BackupFileCollector::class);
        $this->app->singleton(BackupArchiveService::class);
        $this->app->singleton(BackupCipher::class);
        $this->app->singleton(BackupRestoreTargetGuard::class);
        $this->app->bind(BackupDatabaseDumper::class, NativeDatabaseDumper::class);
        $this->app->bind(BackupDatabaseRestorer::class, NativeDatabaseRestorer::class);
        $this->app->bind(BackupApplicationGate::class, LaravelBackupApplicationGate::class);
        $this->app->bind(BackupStorage::class, S3BackupStorage::class);
        $this->app->singleton(AuditBackupService::class);
        $this->app->singleton(AuditBackupVerificationService::class);
        $this->app->singleton(AuditBackupRestoreService::class);

        $this->registerGuardedDatabaseConnections();

        $this->app->bind(AuditLogger::class, SpatieAuditLogger::class);
        $this->app->bind(AuditTransactionManager::class, DatabaseAuditTransactionManager::class);
    }

    public function boot(): void
    {
        $this->app->make(AuditConfigurationGuard::class)->assertSafe();
        $this->app->make(SpatieActivityGuard::class)->register();

        Gate::policy(AuditActivity::class, AuditActivityPolicy::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                AuditStatusCommand::class,
                AuditCheckCommand::class,
                AuditFindCommand::class,
                AuditIncidentsCommand::class,
                AuditAlertTestCommand::class,
                AuditPostDeployCommand::class,
                AuditBackupCommand::class,
                AuditBackupListCommand::class,
                AuditBackupVerifyCommand::class,
                AuditRestoreCommand::class,
            ]);
        }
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
