<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use App\Shared\Notifications\Exceptions\NotificationProducerNotAllowedException;
use App\Shared\Notifications\Providers\NotificationServiceProvider;
use App\Shared\Notifications\Services\LaravelNotificationDispatcher;
use App\Shared\Notifications\Support\NotificationProducerValidator;
use Tests\TestCase;

class NotificationFoundationTest extends TestCase
{
    private function request(string $producer = 'employees', array $channels = [NotificationChannel::Internal]): NotificationRequestData
    {
        return new NotificationRequestData(
            producer: new NotificationProducerData($producer),
            idempotencyKey: 'request-0001',
            notificationType: 'employees.contract_expiring',
            recipient: new NotificationRecipientData(42),
            channels: $channels,
            content: new NotificationContentData('Titre', 'Corps'),
        );
    }

    public function test_notification_provider_is_registered_once_in_the_application(): void
    {
        $configuredProviders = require base_path('bootstrap/providers.php');
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        $this->assertSame(
            1,
            count(array_keys($configuredProviders, NotificationServiceProvider::class, true)),
        );
        $this->assertContains(NotificationServiceProvider::class, $loadedProviders);
        $this->assertSame(
            1,
            count(array_keys($loadedProviders, NotificationServiceProvider::class, true)),
        );
    }

    public function test_public_contract_resolves_to_a_singleton_laravel_dispatcher(): void
    {
        $dispatcher = $this->app->make(NotificationDispatcher::class);

        $this->assertInstanceOf(LaravelNotificationDispatcher::class, $dispatcher);
        $this->assertSame($dispatcher, $this->app->make(NotificationDispatcher::class));
    }

    public function test_configured_producer_whitelist_contains_the_ten_declared_domains(): void
    {
        $this->assertSame([
            'employees',
            'contracts',
            'social_rules',
            'planning',
            'sites',
            'time_tracking',
            'leave',
            'travel',
            'payroll_preparation',
            'documents',
        ], $this->app->make(NotificationProducerValidator::class)->allowedProducers());
    }

    public function test_all_whitelisted_producers_are_accepted_by_validator(): void
    {
        $validator = $this->app->make(NotificationProducerValidator::class);

        foreach ($validator->allowedProducers() as $code) {
            $validator->assertAllowed(new NotificationProducerData($code));
        }

        $this->addToAssertionCount(10);
    }

    public function test_unknown_producer_is_rejected_by_validator(): void
    {
        $this->expectException(NotificationProducerNotAllowedException::class);

        $this->app->make(NotificationProducerValidator::class)
            ->assertAllowed(new NotificationProducerData('unknown_domain'));
    }

    public function test_invalid_configured_producer_entries_are_not_trusted(): void
    {
        config()->set('notifications.producers', [
            'employees',
            'Invalid Producer',
            42,
            'employees',
            'documents',
        ]);

        $validator = $this->app->make(NotificationProducerValidator::class);

        $this->assertSame(['employees', 'documents'], $validator->allowedProducers());

        $this->expectException(NotificationProducerNotAllowedException::class);
        $validator->assertAllowed(new NotificationProducerData('contracts'));
    }

    public function test_dispatcher_rejects_unknown_producer_before_claiming_channel_availability(): void
    {
        $this->expectException(NotificationProducerNotAllowedException::class);

        $this->app->make(NotificationDispatcher::class)
            ->dispatch($this->request(producer: 'unknown_domain'));
    }

    public function test_dispatcher_never_presents_unavailable_channels_as_operational(): void
    {
        config()->set('mail.default', 'log');

        try {
            $this->app->make(NotificationDispatcher::class)->dispatch($this->request(channels: [
                NotificationChannel::Internal,
                NotificationChannel::Email,
            ]));
            $this->fail('Un canal non configuré ne doit pas être présenté comme opérationnel.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertStringContainsString('internal', $exception->getMessage());
            $this->assertStringContainsString('email', $exception->getMessage());
            $this->assertStringNotContainsString('database', $exception->getMessage());
            $this->assertDoesNotMatchRegularExpression('/\bmail\b/i', $exception->getMessage());
        }
    }
}
