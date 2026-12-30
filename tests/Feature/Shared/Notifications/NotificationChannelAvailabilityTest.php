<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use Illuminate\Database\Schema\Blueprint;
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

    public function test_sync_queue_is_accepted_in_testing_for_internal_channel(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set('queue.default', 'sync');
        $this->app['env'] = 'testing';

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendQueuedNotifications::class, 1);
    }

    public function test_sync_queue_is_accepted_in_testing_for_email_channel(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set([
            'queue.default' => 'sync',
            'mail.default' => 'array',
        ]);
        $this->app['env'] = 'testing';

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendQueuedNotifications::class, 1);
    }

    public function test_sync_queue_is_rejected_in_production_for_internal_channel(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set('queue.default', 'sync');
        $this->app['env'] = 'production';

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Le canal interne ne doit pas être accepté en exécution synchrone en production.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
        }

        Queue::assertNothingPushed();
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
            $this->assertSame(
                'Canal de notification indisponible : email.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('smtp-secret-user', $exception->getMessage());
            $this->assertStringNotContainsString('smtp-secret-password', $exception->getMessage());
            $this->assertStringNotContainsString('smtp.example.test', $exception->getMessage());
            $this->assertStringNotContainsString('sync', strtolower($exception->getMessage()));
        }

        Queue::assertNothingPushed();
    }

    public function test_database_queue_is_available_when_configured_connection_and_table_exist(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set('database.connections.queue_database', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        Schema::connection('queue_database')->create('custom_queue_jobs', function (Blueprint $table): void {
            $table->id();
        });

        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'queue_database',
            'queue.connections.database.table' => 'custom_queue_jobs',
            'mail.default' => 'array',
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        $this->assertCount(2, $result->distributions);
        Queue::assertPushedTimes(SendQueuedNotifications::class, 2);
    }

    public function test_database_queue_is_rejected_when_configured_table_does_not_exist(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'queue.connections.database.table' => 'missing_secret_jobs_table',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Une table de queue absente doit rendre le canal indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('missing_secret_jobs_table', $exception->getMessage());
            $this->assertStringNotContainsString('sqlite', strtolower($exception->getMessage()));
        }

        Queue::assertNothingPushed();
    }

    public function test_database_queue_is_rejected_when_configured_connection_is_missing(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'missing_secret_queue_connection',
            'queue.connections.database.table' => 'jobs',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal, NotificationChannel::Email],
            ));

            $this->fail('Une connexion de queue absente doit rendre les canaux indisponibles.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal, email.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('missing_secret_queue_connection', $exception->getMessage());
            $this->assertStringNotContainsString('jobs', strtolower($exception->getMessage()));
            $this->assertStringNotContainsString('sql', strtolower($exception->getMessage()));
        }

        Queue::assertNothingPushed();
    }

    public function test_database_queue_is_rejected_when_configured_connection_is_inaccessible_without_leaking_details(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        $missingDatabasePath = storage_path('framework/testing/missing_secret_queue_database.sqlite');
        $this->assertFileDoesNotExist($missingDatabasePath);

        config()->set('database.connections.queue_broken_secret', [
            'driver' => 'sqlite',
            'database' => $missingDatabasePath,
            'prefix' => '',
        ]);

        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'queue_broken_secret',
            'queue.connections.database.table' => 'secret_jobs_table',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Une connexion de queue inaccessible doit rendre le canal indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('queue_broken_secret', $exception->getMessage());
            $this->assertStringNotContainsString('secret_jobs_table', $exception->getMessage());
            $this->assertStringNotContainsString($missingDatabasePath, $exception->getMessage());
            $this->assertStringNotContainsString('sqlite', strtolower($exception->getMessage()));
            $this->assertStringNotContainsString('sqlstate', strtolower($exception->getMessage()));
        }

        Queue::assertNothingPushed();
    }

    public function test_other_configured_queue_drivers_remain_available(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set('queue.connections.failover.connections', ['redis', 'sqs']);
        config()->set('queue.connections.roundrobin', [
            'driver' => 'roundrobin',
            'connections' => ['beanstalkd', 'deferred'],
        ]);

        foreach (['redis', 'sqs', 'beanstalkd', 'failover', 'roundrobin'] as $queueConnection) {
            config()->set('queue.default', $queueConnection);

            $result = $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->assertCount(1, $result->distributions, "Le driver {$queueConnection} doit rester disponible.");
        }

        Queue::assertPushedTimes(SendQueuedNotifications::class, 5);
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
