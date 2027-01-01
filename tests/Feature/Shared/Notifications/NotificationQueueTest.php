<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class NotificationQueueTest extends NotificationDeliveryTestCase
{
    public function test_notifications_are_queued_as_technical_jobs_without_sensitive_payload(): void
    {
        $recipient = $this->createRecipient('queue-secret-recipient@example.test');
        Queue::fake();
        Mail::fake();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
            idempotencyKey: 'queue-secret-idempotency-key',
            title: 'Titre confidentiel en attente',
            body: 'Contenu RH sensible en attente',
        ));

        $this->assertSame(2, count($result->distributions));
        $this->assertSame(
            [NotificationDistributionStatus::Planned, NotificationDistributionStatus::Planned],
            array_map(
                static fn ($distribution): NotificationDistributionStatus => $distribution->status,
                $result->distributions,
            ),
        );

        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);

        $jobs = Queue::pushed(SendNotificationDistribution::class);
        $this->assertCount(2, $jobs);

        $expectedIds = array_map(
            static fn ($distribution): string => $distribution->distributionId,
            $result->distributions,
        );
        $actualIds = $jobs->map(
            static fn (SendNotificationDistribution $job): string => $job->distributionId,
        )->all();

        $this->assertSame($expectedIds, $actualIds);

        foreach ($jobs as $job) {
            $this->assertInstanceOf(ShouldQueue::class, $job);
            $this->assertInstanceOf(ShouldQueueAfterCommit::class, $job);
            $this->assertTrue($job->afterCommit);

            $serialized = serialize($job);

            $this->assertStringNotContainsString('queue-secret-recipient@example.test', $serialized);
            $this->assertStringNotContainsString('queue-secret-idempotency-key', $serialized);
            $this->assertStringNotContainsString('Titre confidentiel en attente', $serialized);
            $this->assertStringNotContainsString('Contenu RH sensible en attente', $serialized);
        }
    }

    public function test_queue_uses_the_existing_application_configuration_and_only_technical_ids_in_payload(): void
    {
        $recipient = $this->createRecipient('database-queue-secret@example.test');

        config()->set([
            'queue.default' => 'database',
            'queue.connections.database.queue' => 'notifications-test',
            'queue.connections.database.connection' => null,
        ]);

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
            idempotencyKey: 'database-queue-idempotency-secret',
            title: 'Titre secret file de queue',
            body: 'Corps secret file de queue',
        ));

        $jobs = DB::table('jobs')->orderBy('id')->get();

        $this->assertCount(2, $jobs);

        foreach ($jobs as $jobRow) {
            $this->assertSame('notifications-test', $jobRow->queue);

            $rawPayload = (string) $jobRow->payload;
            $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(
                SendNotificationDistribution::class,
                $payload['data']['commandName'] ?? null,
            );
            $this->assertSame(1, $payload['maxTries'] ?? null);
            $this->assertSame(1, $payload['maxExceptions'] ?? null);
            $this->assertSame(60, $payload['timeout'] ?? null);
            $this->assertStringNotContainsString('database-queue-secret@example.test', $rawPayload);
            $this->assertStringNotContainsString('database-queue-idempotency-secret', $rawPayload);
            $this->assertStringNotContainsString('Titre secret file de queue', $rawPayload);
            $this->assertStringNotContainsString('Corps secret file de queue', $rawPayload);
        }

        $expectedIds = array_map(
            static fn ($distribution): string => $distribution->distributionId,
            $result->distributions,
        );

        foreach ($expectedIds as $expectedId) {
            $this->assertDatabaseHas('notification_distributions', [
                'id' => $expectedId,
                'status' => NotificationDistributionStatus::Planned->value,
                'attempt_count' => 0,
            ]);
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
