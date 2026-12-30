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
    private const string NORMALIZED_EMAIL = 'alice@example.test';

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
                'email' => self::NORMALIZED_EMAIL,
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

    public function test_email_channel_without_normalized_address_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestFingerprint()->canonicalPayload(
            $this->request(channels: [NotificationChannel::Email]),
        );
    }

    public function test_email_channel_with_null_normalized_address_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestFingerprint()->canonicalPayload(
            $this->request(channels: [NotificationChannel::Email]),
            null,
        );
    }

    public function test_email_channel_with_invalid_normalized_address_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestFingerprint()->canonicalPayload(
            $this->request(channels: [NotificationChannel::Email]),
            'not-an-email',
        );
    }

    public function test_email_channel_with_two_different_addresses_produces_different_fingerprints(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('e', 32)));

        $first = $fingerprint->forRequest(
            $this->request(channels: [NotificationChannel::Email]),
            'alice@example.test',
        );
        $second = $fingerprint->forRequest(
            $this->request(channels: [NotificationChannel::Email]),
            'bob@example.test',
        );

        $this->assertNotSame($first, $second);
    }

    public function test_email_channel_with_equivalent_addresses_after_normalization_produces_same_fingerprint(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('f', 32)));

        $first = $fingerprint->forRequest(
            $this->request(channels: [NotificationChannel::Email]),
            'Alice@Example.TEST',
        );
        $second = $fingerprint->forRequest(
            $this->request(channels: [NotificationChannel::Email]),
            '  alice@example.test  ',
        );

        $this->assertSame($first, $second);
    }

    public function test_internal_channel_without_normalized_address_produces_valid_fingerprint(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('g', 32)));

        $request = $this->request(channels: [NotificationChannel::Internal]);
        $payload = $fingerprint->canonicalPayload($request);
        $hash = $fingerprint->forRequest($request);

        $this->assertSame([
            'type' => 'user',
            'id' => 42,
        ], $payload['recipient']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function test_internal_channel_with_normalized_address_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestFingerprint()->canonicalPayload(
            $this->request(channels: [NotificationChannel::Internal]),
            self::NORMALIZED_EMAIL,
        );
    }

    public function test_channel_order_does_not_change_fingerprint(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));

        $first = $fingerprint->forRequest($this->request(channels: [
            NotificationChannel::Internal,
            NotificationChannel::Email,
        ]), self::NORMALIZED_EMAIL);
        $second = $fingerprint->forRequest($this->request(channels: [
            NotificationChannel::Email,
            NotificationChannel::Internal,
        ]), self::NORMALIZED_EMAIL);

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
    }

    public function test_any_canonical_dimension_change_changes_fingerprint(): void
    {
        $fingerprint = new NotificationRequestFingerprint;
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));

        $reference = $fingerprint->forRequest($this->request(), self::NORMALIZED_EMAIL);

        $variants = [
            $fingerprint->forRequest($this->request(producer: 'contracts'), self::NORMALIZED_EMAIL),
            $fingerprint->forRequest($this->request(type: 'employees.contract_signed'), self::NORMALIZED_EMAIL),
            $fingerprint->forRequest($this->request(recipient: 43), self::NORMALIZED_EMAIL),
            $fingerprint->forRequest($this->request(channels: [NotificationChannel::Internal])),
            $fingerprint->forRequest($this->request(title: 'Autre titre'), self::NORMALIZED_EMAIL),
            $fingerprint->forRequest($this->request(body: 'Autre corps'), self::NORMALIZED_EMAIL),
            $fingerprint->forRequest(
                $this->request(actionLabel: 'Action', actionUrl: '/admin'),
                self::NORMALIZED_EMAIL,
            ),
        ];

        foreach ($variants as $variant) {
            $this->assertNotSame($reference, $variant);
        }
    }

    public function test_fingerprint_depends_on_application_key(): void
    {
        $fingerprint = new NotificationRequestFingerprint;

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('c', 32)));
        $first = $fingerprint->forRequest($this->request(), self::NORMALIZED_EMAIL);

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('d', 32)));
        $second = $fingerprint->forRequest($this->request(), self::NORMALIZED_EMAIL);

        $this->assertNotSame($first, $second);
    }

    public function test_missing_application_key_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        config()->set('app.key', null);

        new NotificationRequestFingerprint()->forRequest(
            $this->request(channels: [NotificationChannel::Internal]),
        );
    }
}
