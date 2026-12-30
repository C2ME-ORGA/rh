<?php

namespace App\Shared\Notifications\Providers;

use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Services\LaravelNotificationDispatcher;
use App\Shared\Notifications\Support\MailChannelInspector;
use App\Shared\Notifications\Support\NotificationChannelAvailability;
use App\Shared\Notifications\Support\NotificationProducerValidator;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
use Illuminate\Support\ServiceProvider;

final class NotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(NotificationProducerValidator::class);
        $this->app->singleton(NotificationRequestFingerprint::class);
        $this->app->singleton(MailChannelInspector::class);
        $this->app->singleton(NotificationChannelAvailability::class);
        $this->app->singleton(NotificationRecipientResolver::class);
        $this->app->singleton(NotificationDispatcher::class, LaravelNotificationDispatcher::class);
    }
}
