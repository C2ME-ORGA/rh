<?php

namespace App\Shared\Notifications\Providers;

use App\Shared\Notifications\Channels\IdempotentDatabaseChannel;
use App\Shared\Notifications\Console\Commands\NotificationDispatchDueCommand;
use App\Shared\Notifications\Console\Commands\NotificationExpireRetriesCommand;
use App\Shared\Notifications\Console\Commands\NotificationMaintenanceCommand;
use App\Shared\Notifications\Console\Commands\NotificationReconcileCommand;
use App\Shared\Notifications\Console\Commands\NotificationStatusCommand;
use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Services\LaravelNotificationDispatcher;
use App\Shared\Notifications\Services\NotificationChannelExecutor;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Services\NotificationDistributionProcessor;
use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use App\Shared\Notifications\Services\NotificationFailureClassifier;
use App\Shared\Notifications\Services\NotificationMaintenanceService;
use App\Shared\Notifications\Services\NotificationOperationalStatusService;
use App\Shared\Notifications\Services\NotificationPayloadLoader;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Services\NotificationRetryPolicy;
use App\Shared\Notifications\Support\MailChannelInspector;
use App\Shared\Notifications\Support\NotificationChannelAvailability;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationNativePayloadMigrator;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationProducerValidator;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
use App\Shared\Notifications\Support\NotificationSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\ServiceProvider;

final class NotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(NotificationProducerValidator::class);
        $this->app->singleton(NotificationKeyRing::class);
        $this->app->singleton(NotificationPayloadCipher::class);
        $this->app->singleton(NotificationNativePayloadMigrator::class);
        $this->app->singleton(NotificationRequestFingerprint::class);
        $this->app->singleton(MailChannelInspector::class);
        $this->app->singleton(NotificationChannelAvailability::class);
        $this->app->singleton(NotificationRecipientResolver::class);
        $this->app->singleton(NotificationRegistry::class);
        $this->app->singleton(NotificationRetryPolicy::class);
        $this->app->singleton(NotificationFailureClassifier::class);
        $this->app->singleton(NotificationDistributionScheduler::class);
        $this->app->singleton(NotificationDistributionExecutionGuard::class);
        $this->app->singleton(NotificationReconciliationService::class);
        $this->app->singleton(NotificationOperationalStatusService::class);
        $this->app->singleton(NotificationMaintenanceService::class);
        $this->app->singleton(NotificationDistributionClaimer::class);
        $this->app->singleton(NotificationPayloadLoader::class);
        $this->app->singleton(NotificationChannelExecutor::class);
        $this->app->singleton(NotificationDistributionFinalizer::class);
        $this->app->singleton(NotificationDistributionProcessor::class);
        $this->app->singleton(NotificationDispatcher::class, LaravelNotificationDispatcher::class);
    }

    public function boot(): void
    {
        $this->app->afterResolving(
            ChannelManager::class,
            static function (ChannelManager $manager): void {
                $manager->extend(
                    'database',
                    function ($app) {
                        return $app->make(IdempotentDatabaseChannel::class);
                    },
                );
            },
        );

        if ($this->app->resolved(ChannelManager::class)) {
            $manager = $this->app->make(ChannelManager::class);
            $manager->extend(
                'database',
                function ($app) {
                    return $app->make(IdempotentDatabaseChannel::class);
                },
            );
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                NotificationMaintenanceCommand::class,
                NotificationDispatchDueCommand::class,
                NotificationExpireRetriesCommand::class,
                NotificationReconcileCommand::class,
                NotificationStatusCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            NotificationSchedule::register($schedule);
        });
    }
}
