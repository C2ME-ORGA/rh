<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class NotificationQueueTest extends NotificationDeliveryTestCase
{
    public function test_notifications_are_queued_and_transport_is_not_executed_synchronously(): void
    {
        $recipient = $this->createRecipient();
        Queue::fake();
        Mail::fake();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        $this->assertSame(2, count($result->distributions));
        $this->assertSame(
            [NotificationDistributionStatus::Planned, NotificationDistributionStatus::Planned],
            array_map(
                static fn ($distribution): NotificationDistributionStatus => $distribution->status,
                $result->distributions,
            ),
        );

        Queue::assertPushedTimes(SendQueuedNotifications::class, 2);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);

        $journeys = Queue::pushed(SendQueuedNotifications::class);
        $this->assertCount(2, $journeys);

        foreach ($journeys as $job) {
            $this->assertTrue($job->notification instanceof ShouldQueue);
            $this->assertTrue($job->notification instanceof ShouldQueueAfterCommit);
            $this->assertTrue($job->afterCommit);
        }

        $this->assertSame(
            [['database'], ['mail']],
            $journeys->map(static fn (SendQueuedNotifications $job): array => $job->channels)->all(),
        );
    }

    public function test_queue_uses_the_existing_application_configuration(): void
    {
        $recipient = $this->createRecipient();

        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.queue' => 'notifications-test',
            'queue.connections.database.connection' => null,
        ]);

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        $jobs = DB::table('jobs')->orderBy('id')->get();

        $this->assertCount(2, $jobs);

        foreach ($jobs as $job) {
            $this->assertSame('notifications-test', $job->queue);
        }

        foreach ($jobs as $job) {
            $payload = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(SendQueuedNotifications::class, $payload['data']['commandName'] ?? null);
        }

        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], $this->sentMessages());
    }

    public function test_queue_enqueue_error_is_not_reported_as_accepted_and_leaks_no_data(): void
    {
        $recipient = $this->createRecipient('queue@example.test');
        Queue::fake();
        Queue::beforePushing(static function (): void {
            throw new RuntimeException('queue-secret-database-password');
        });

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
                title: 'Titre confidentiel',
                body: 'Contenu RH sensible',
            ));

            $this->fail('Une erreur de mise en queue ne doit pas être présentée comme acceptée.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La distribution de la notification a échoué.', $exception->getMessage());
            $this->assertStringNotContainsString('queue-secret', $exception->getMessage());
            $this->assertStringNotContainsString('Titre confidentiel', $exception->getMessage());
            $this->assertStringNotContainsString('Contenu RH sensible', $exception->getMessage());
            $this->assertStringNotContainsString('queue@example.test', $exception->getMessage());
        }

        Queue::assertNothingPushed();
        $this->assertSame([], $this->sentMessages());
    }
}
