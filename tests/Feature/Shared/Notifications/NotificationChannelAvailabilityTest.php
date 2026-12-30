<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class NotificationChannelAvailabilityTest extends NotificationDeliveryTestCase
{
    public function test_internal_channel_is_unavailable_when_notifications_table_is_missing(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        Schema::drop('notifications');

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Le canal interne ne doit pas être présenté comme opérationnel sans stockage.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertStringContainsString('internal', $exception->getMessage());
            $this->assertStringNotContainsString('database', strtolower($exception->getMessage()));
        }

        Queue::assertNothingPushed();
    }

    public function test_email_channel_is_unavailable_with_log_mailer_without_exposing_configuration(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        Mail::fake();
        config()->set([
            'mail.default' => 'log',
            'mail.mailers.log.channel' => 'secret-mail-channel',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
            ));

            $this->fail('Le transport log ne doit pas être présenté comme opérationnel.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertStringContainsString('email', $exception->getMessage());
            $this->assertStringNotContainsString('log', strtolower($exception->getMessage()));
            $this->assertStringNotContainsString('secret-mail-channel', $exception->getMessage());
        }

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    }

    public function test_email_channel_is_unavailable_with_invalid_sender_address(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set('mail.from.address', 'not-an-email');

        $this->expectException(NotificationChannelUnavailableException::class);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
            ));
        } finally {
            Queue::assertNothingPushed();
        }
    }

    public function test_unavailable_channels_are_listed_without_technical_channel_names(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        Schema::drop('notifications');
        config()->set('mail.default', 'log');

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal, NotificationChannel::Email],
            ));

            $this->fail('Aucun canal indisponible ne doit être accepté.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertStringContainsString('internal', $exception->getMessage());
            $this->assertStringContainsString('email', $exception->getMessage());
            $this->assertStringNotContainsString('database', strtolower($exception->getMessage()));
            $this->assertDoesNotMatchRegularExpression('/\bmail\b/i', $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_unavailable_email_refuses_the_whole_request_without_partial_internal_dispatch(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set('mail.default', 'log');

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal, NotificationChannel::Email],
            ));

            $this->fail('Une demande incluant un canal indisponible ne doit pas être partiellement acceptée.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertStringContainsString('email', $exception->getMessage());
            $this->assertStringNotContainsString('internal', $exception->getMessage());
        }

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_internal_channel_remains_available_when_email_channel_is_unavailable(): void
    {
        $recipient = $this->createRecipient();
        config()->set('mail.default', 'log');

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        $this->assertSame(1, $recipient->notifications()->count());
    }

    public function test_email_channel_rejects_sync_queue_in_production_to_avoid_synchronous_smtp(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'smtp-secret-user',
            'mail.mailers.smtp.password' => 'smtp-secret-password',
            'queue.default' => 'sync',
        ]);
        $this->app['env'] = 'production';

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
            ));

            $this->fail('Le canal e-mail ne doit pas être accepté en envoi synchrone en production.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertStringContainsString('email', $exception->getMessage());
            $this->assertStringNotContainsString('smtp-secret-user', $exception->getMessage());
            $this->assertStringNotContainsString('smtp-secret-password', $exception->getMessage());
            $this->assertStringNotContainsString('smtp.example.test', $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_email_channel_is_available_with_valid_smtp_and_asynchronous_queue_configuration(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'smtp-user',
            'mail.mailers.smtp.password' => 'smtp-password',
            'queue.default' => 'redis',
        ]);
        $this->app['env'] = 'production';

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        $this->assertCount(2, $result->distributions);
        Queue::assertPushedTimes(SendQueuedNotifications::class, 2);
    }
}
