<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;
use Illuminate\Support\Facades\DB;

class NotificationInternalDeliveryTest extends NotificationDeliveryTestCase
{
    public function test_internal_channel_distributes_to_existing_user_with_native_laravel_storage(): void
    {
        $recipient = $this->createRecipient();

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: 'Contrat à renouveler',
            body: 'Le contrat arrive à échéance.',
            actionLabel: 'Ouvrir le dossier',
            actionUrl: '/admin/employees',
        ));

        $this->assertSame(NotificationRequestOutcome::Accepted, $result->outcome);
        $this->assertCount(1, $result->distributions);
        $this->assertSame(NotificationChannel::Internal, $result->distributions[0]->channel);
        $this->assertSame(NotificationDistributionStatus::Planned, $result->distributions[0]->status);
        $this->assertSame(0, $result->distributions[0]->attempts);
        $this->assertNull($result->distributions[0]->lastAttemptAt);
        $this->assertNull($result->distributions[0]->processedAt);

        $this->assertDatabaseCount('notifications', 1);

        $notification = $recipient->notifications()->firstOrFail();

        $this->assertSame('employees.contract_expiring', $notification->type);
        $this->assertSame([
            'title' => 'Contrat à renouveler',
            'body' => 'Le contrat arrive à échéance.',
            'action_label' => 'Ouvrir le dossier',
            'action_url' => '/admin/employees',
        ], $notification->data);
    }

    public function test_internal_notification_content_has_only_contract_fields(): void
    {
        $recipient = $this->createRecipient();

        $this->dispatch($this->request(
            userId: $recipient->id,
            title: 'Titre',
            body: "Première ligne\nDeuxième ligne",
        ));

        $notification = $recipient->notifications()->firstOrFail();

        $this->assertSame([
            'title' => 'Titre',
            'body' => "Première ligne\nDeuxième ligne",
            'action_label' => null,
            'action_url' => null,
        ], $notification->data);
        $this->assertArrayNotHasKey('producer', $notification->data);
        $this->assertArrayNotHasKey('idempotency_key', $notification->data);
        $this->assertArrayNotHasKey('recipient', $notification->data);
    }

    public function test_internal_notifications_are_isolated_between_users(): void
    {
        $recipient = $this->createRecipient('recipient@example.test');
        $otherUser = $this->createRecipient('other@example.test');

        $this->dispatch($this->request(userId: $recipient->id));

        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertSame(0, $otherUser->notifications()->count());
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $recipient->id,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $otherUser->id,
        ]);
    }

    public function test_unknown_recipient_is_rejected_without_creating_notification(): void
    {
        $this->expectException(NotificationRecipientUnavailableException::class);
        $this->expectExceptionMessage('Le destinataire de la notification est indisponible.');

        try {
            $this->dispatch($this->request(userId: 999999));
        } finally {
            $this->assertDatabaseCount('notifications', 0);
        }
    }

    public function test_internal_channel_does_not_validate_or_store_email_address(): void
    {
        $recipient = $this->createRecipient('invalid-email-is-not-used-for-internal@');

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        $this->assertSame(1, $recipient->notifications()->count());
        $this->assertSame([], DB::table('notifications')->get()->flatMap(
            static fn (object $row): array => [json_decode((string) $row->data, true)],
        )->filter(static fn (mixed $payload): bool => is_array($payload) && array_key_exists('email', $payload))->all());
    }
}
