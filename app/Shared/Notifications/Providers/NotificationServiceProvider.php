<?php

namespace App\Shared\Notifications\Providers;

use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Services\LaravelNotificationDispatcher;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\MailChannelInspector;
use App\Shared\Notifications\Support\NotificationChannelAvailability;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationNativePayloadMigrator;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationProducerValidator;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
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
        $this->app->singleton(NotificationDispatcher::class, LaravelNotificationDispatcher::class);
    }
}
