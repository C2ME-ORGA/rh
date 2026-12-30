<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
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
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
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
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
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

    public function test_failover_is_available_when_first_destination_is_unavailable_and_second_is_available(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        $this->configureDatabaseQueueConnection('failover_primary', 'missing_failover_jobs');
        $this->configureDatabaseQueueConnection('failover_secondary', 'jobs');

        config()->set([
            'queue.connections.failover_test' => [
                'driver' => 'failover',
                'connections' => ['failover_primary', 'failover_secondary'],
            ],
            'queue.default' => 'failover_test',
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_failover_is_available_when_first_destination_is_available_and_second_is_unavailable(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        $this->configureDatabaseQueueConnection('failover_primary', 'jobs');
        $this->configureDatabaseQueueConnection('failover_secondary', 'missing_failover_jobs');

        config()->set([
            'queue.connections.failover_test' => [
                'driver' => 'failover',
                'connections' => ['failover_primary', 'failover_secondary'],
            ],
            'queue.default' => 'failover_test',
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_failover_is_unavailable_when_all_destinations_are_unavailable(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        $this->configureDatabaseQueueConnection('failover_primary', 'missing_failover_jobs_primary');
        $this->configureDatabaseQueueConnection('failover_secondary', 'missing_failover_jobs_secondary');

        config()->set([
            'queue.connections.failover_test' => [
                'driver' => 'failover',
                'connections' => ['failover_primary', 'failover_secondary'],
            ],
            'queue.default' => 'failover_test',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Un failover sans destination opérationnelle doit être indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('failover_primary', $exception->getMessage());
            $this->assertStringNotContainsString('missing_failover_jobs_primary', $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_failover_is_available_with_a_single_operational_destination(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.failover_single' => [
                'driver' => 'failover',
                'connections' => ['redis'],
            ],
            'queue.default' => 'failover_single',
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_failover_is_unavailable_with_a_single_unavailable_destination(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.failover_single' => [
                'driver' => 'failover',
                'connections' => ['missing_failover_single_destination'],
            ],
            'queue.default' => 'failover_single',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Un failover dont l’unique destination est indisponible doit être indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('missing_failover_single_destination', $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_failover_supports_nested_configurations(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.failover_inner' => [
                'driver' => 'failover',
                'connections' => ['missing_inner_primary', 'redis'],
            ],
            'queue.connections.failover_outer' => [
                'driver' => 'failover',
                'connections' => ['missing_outer_primary', 'failover_inner'],
            ],
            'queue.default' => 'failover_outer',
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        config()->set('queue.connections.failover_inner.connections', [
            'missing_inner_primary',
            'missing_inner_secondary',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Un failover imbriqué sans destination opérationnelle doit être indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
        }

        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_failover_falls_back_to_the_operational_secondary_destination(): void
    {
        $recipient = $this->createRecipient();

        $this->configureDatabaseQueueConnection('failover_primary', 'missing_failover_jobs');
        $this->configureDatabaseQueueConnection('failover_secondary', 'jobs');

        config()->set([
            'queue.connections.failover_test' => [
                'driver' => 'failover',
                'connections' => ['failover_primary', 'failover_secondary'],
            ],
            'queue.default' => 'failover_test',
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame('default', DB::table('jobs')->value('queue'));
    }

    public function test_roundrobin_is_unavailable_even_when_all_destinations_are_available(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.roundrobin_test' => [
                'driver' => 'roundrobin',
                'connections' => ['redis', 'sqs'],
            ],
            'queue.default' => 'roundrobin_test',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Le driver de queue roundrobin n’est pas supporté par Laravel.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('roundrobin', strtolower($exception->getMessage()));
        }

        Queue::assertNothingPushed();
    }

    public function test_roundrobin_is_unavailable_when_one_destination_is_unavailable(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.roundrobin_test' => [
                'driver' => 'roundrobin',
                'connections' => ['redis', 'missing_roundrobin_destination'],
            ],
            'queue.default' => 'roundrobin_test',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Le driver de queue roundrobin doit rester indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('missing_roundrobin_destination', $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_roundrobin_is_unavailable_when_all_destinations_are_unavailable(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.roundrobin_test' => [
                'driver' => 'roundrobin',
                'connections' => ['missing_roundrobin_primary', 'missing_roundrobin_secondary'],
            ],
            'queue.default' => 'roundrobin_test',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Le driver de queue roundrobin doit rester indisponible.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('missing_roundrobin_primary', $exception->getMessage());
        }

        Queue::assertNothingPushed();
    }

    public function test_roundrobin_nested_configurations_do_not_make_it_available(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.failover_valid' => [
                'driver' => 'failover',
                'connections' => ['redis'],
            ],
            'queue.connections.roundrobin_nested' => [
                'driver' => 'roundrobin',
                'connections' => ['failover_valid', 'sqs'],
            ],
            'queue.connections.failover_with_roundrobin' => [
                'driver' => 'failover',
                'connections' => ['roundrobin_nested', 'redis'],
            ],
            'queue.default' => 'roundrobin_nested',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Un roundrobin imbriqué doit rester indisponible comme driver de queue.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
        }

        Queue::assertNothingPushed();

        config()->set('queue.default', 'failover_with_roundrobin');

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertCount(1, $result->distributions);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_other_configured_queue_drivers_remain_available(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        foreach (['redis', 'sqs', 'beanstalkd', 'deferred', 'background'] as $queueConnection) {
            config()->set('queue.default', $queueConnection);

            $result = $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->assertCount(1, $result->distributions, "Le driver {$queueConnection} doit rester disponible.");
        }

        Queue::assertPushedTimes(SendNotificationDistribution::class, 5);
    }

    public function test_null_queue_driver_is_unavailable(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();

        config()->set([
            'queue.connections.null_test' => [
                'driver' => 'null',
            ],
            'queue.default' => 'null_test',
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Internal],
            ));

            $this->fail('Le driver null ne doit pas être présenté comme opérationnel.');
        } catch (NotificationChannelUnavailableException $exception) {
            $this->assertSame(
                'Canal de notification indisponible : internal.',
                $exception->getMessage(),
            );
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
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    private function configureDatabaseQueueConnection(string $name, string $table): void
    {
        config()->set("queue.connections.{$name}", [
            'driver' => 'database',
            'connection' => null,
            'table' => $table,
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ]);
    }
}
