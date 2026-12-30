<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Enums\NotificationChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class NotificationTransactionTest extends NotificationDeliveryTestCase
{
    public function test_nothing_is_distributed_before_transaction_commit_then_distributed_after_commit(): void
    {
        $recipient = $this->createRecipient('transaction@example.test');

        DB::beginTransaction();

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 2);
        $this->assertSame([], $this->sentMessages());

        DB::commit();

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 2);
        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertCount(1, $this->sentMessages());
    }

    public function test_no_distribution_occurs_after_transaction_rollback(): void
    {
        $recipient = $this->createRecipient('rollback@example.test');

        DB::beginTransaction();

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
        ));

        DB::rollBack();

        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_requests', 0);
        $this->assertDatabaseCount('notification_distributions', 0);
        $this->assertSame([], $this->sentMessages());
        $this->assertSame(0, $recipient->notifications()->count());
    }

    public function test_notification_error_after_commit_does_not_rollback_the_committed_business_operation(): void
    {
        Queue::fake();
        Queue::beforePushing(static function (): void {
            throw new RuntimeException('queue failure');
        });

        $recipient = $this->createRecipient('business@example.test');

        DB::beginTransaction();

        $businessUser = User::factory()->create([
            'email' => 'business-created@example.test',
        ]);

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));

        try {
            DB::commit();
            $this->fail('L’erreur de mise en queue doit être remontée après le commit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('La distribution de la notification a échoué.', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['id' => $businessUser->id]);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 1);
        $this->assertSame([], $this->sentMessages());
    }

    public function test_dispatch_without_active_transaction_distributes_immediately(): void
    {
        $recipient = $this->createRecipient('immediate@example.test');

        $this->dispatch($this->request(userId: $recipient->id));

        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 1);
    }
}
