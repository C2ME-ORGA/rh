<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class NotificationRequestFingerprintTest extends TestCase
{
    private function request(
        string $producer = 'employees',
        string $key = 'request-0001',
        string $type = 'employees.contract_expiring',
        int $recipient = 42,
        array $channels = [NotificationChannel::Internal, NotificationChannel::Email],
        string $title = 'Titre',
        string $body = 'Corps',
        ?string $actionLabel = null,
        ?string $actionUrl = null,
    ): NotificationRequestData {
        return new NotificationRequestData(
            producer: new NotificationProducerData($producer),
            idempotencyKey: $key,
            notificationType: $type,
            recipient: new NotificationRecipientData($recipient),
            channels: $channels,
            content: new NotificationContentData($title, $body, $actionLabel, $actionUrl),
        );
    }

    public function test_canonical_payload_contains_all_required_request_dimensions(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        $payload = $fingerprint->canonicalPayload(
            $this->request(actionLabel: 'Ouvrir', actionUrl: '/admin'),
            'Alice@Example.TEST',
        );

        $this->assertSame([
            'producer' => 'employees',
            'notification_type' => 'employees.contract_expiring',
            'recipient' => [
                'type' => 'user',
                'id' => 42,
                'email' => 'alice@example.test',
            ],
            'channels' => ['email', 'internal'],
            'content' => [
                'title' => 'Titre',
                'body' => 'Corps',
                'action_label' => 'Ouvrir',
                'action_url' => '/admin',
            ],
        ], $payload);
    }

    public function test_channel_order_does_not_change_fingerprint(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));

        $first = $fingerprint->forRequest($this->request(channels: [
            NotificationChannel::Internal,
            NotificationChannel::Email,
        ]));
        $second = $fingerprint->forRequest($this->request(channels: [
            NotificationChannel::Email,
            NotificationChannel::Internal,
        ]));

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
    }

    public function test_any_canonical_dimension_change_changes_fingerprint(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));

        $reference = $fingerprint->forRequest($this->request());

        $variants = [
            $fingerprint->forRequest($this->request(producer: 'contracts')),
            $fingerprint->forRequest($this->request(type: 'employees.contract_signed')),
            $fingerprint->forRequest($this->request(recipient: 43)),
            $fingerprint->forRequest($this->request(channels: [NotificationChannel::Internal])),
            $fingerprint->forRequest($this->request(title: 'Autre titre')),
            $fingerprint->forRequest($this->request(body: 'Autre corps')),
            $fingerprint->forRequest($this->request(actionLabel: 'Action', actionUrl: '/admin')),
        ];

        foreach ($variants as $variant) {
            $this->assertNotSame($reference, $variant);
        }
    }

    public function test_fingerprint_depends_on_application_key(): void
    {
        $fingerprint = new NotificationRequestFingerprint;

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('c', 32)));
        $first = $fingerprint->forRequest($this->request());

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('d', 32)));
        $second = $fingerprint->forRequest($this->request());

        $this->assertNotSame($first, $second);
    }

    public function test_normalized_email_is_rejected_when_email_channel_is_not_requested(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestFingerprint()->canonicalPayload(
            $this->request(channels: [NotificationChannel::Internal]),
            'alice@example.test',
        );
    }

    public function test_invalid_normalized_email_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestFingerprint()->canonicalPayload(
            $this->request(channels: [NotificationChannel::Email]),
            'not-an-email',
        );
    }

    public function test_missing_application_key_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        config()->set('app.key', null);

        new NotificationRequestFingerprint()->forRequest($this->request());
    }
}
