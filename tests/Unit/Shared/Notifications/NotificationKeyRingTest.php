<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationCryptographicFailure;
use App\Shared\Notifications\Support\NotificationKeyRing;
use Tests\TestCase;

class NotificationKeyRingTest extends TestCase
{
    private function encodedKey(string $byte): string
    {
        return 'base64:'.base64_encode(str_repeat($byte, 32));
    }

    public function test_current_key_derives_distinct_usage_keys_and_a_nonsecret_identifier(): void
    {
        config()->set('app.key', $this->encodedKey('a'));
        config()->set('app.previous_keys', []);

        $ring = new NotificationKeyRing;
        $keys = $ring->all();

        $this->assertCount(1, $keys);

        $key = $keys[0];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key->id);
        $this->assertStringNotContainsString(base64_encode(str_repeat('a', 32)), $key->id);

        $fingerprint = $key->fingerprintHash('canonical-payload');
        $idempotencyHash = $key->idempotencyKeyHash('canonical-payload');
        $rawKey = str_repeat('a', 32);

        $this->assertSame($fingerprint, $key->fingerprintHash('canonical-payload'));
        $this->assertSame($idempotencyHash, $key->idempotencyKeyHash('canonical-payload'));
        $this->assertNotSame($fingerprint, $idempotencyHash);
        $this->assertNotSame(
            $fingerprint,
            hash_hmac('sha256', 'canonical-payload', $rawKey),
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $idempotencyHash);
    }

    public function test_current_and_previous_keys_are_supported_for_historical_verification(): void
    {
        $oldKey = $this->encodedKey('b');
        $newKey = $this->encodedKey('c');

        config()->set('app.key', $oldKey);
        config()->set('app.previous_keys', []);
        $oldKeyValue = (new NotificationKeyRing)->current();

        config()->set('app.key', $newKey);
        config()->set('app.previous_keys', [$oldKey, $newKey]);

        $ring = new NotificationKeyRing;
        $keys = $ring->all();

        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0]->id, $oldKeyValue->id);
        $this->assertSame($keys[0]->id, $ring->current()->id);

        $resolvedOldKey = $ring->findById($oldKeyValue->id);

        $this->assertNotNull($resolvedOldKey);
        $this->assertSame(
            $oldKeyValue->fingerprintHash('historical-payload'),
            $resolvedOldKey->fingerprintHash('historical-payload'),
        );
        $this->assertNull($ring->findById(str_repeat('0', 64)));
    }

    public function test_missing_or_invalid_application_key_fails_closed_without_leaking_key_material(): void
    {
        config()->set('app.key', null);
        config()->set('app.previous_keys', []);

        try {
            (new NotificationKeyRing)->all();
            $this->fail('Une clé applicative absente doit rendre le trousseau indisponible.');
        } catch (NotificationCryptographicException $exception) {
            $this->assertSame(NotificationCryptographicFailure::KeyUnavailable, $exception->failure);
            $this->assertSame(
                'Le chiffrement des notifications est indisponible.',
                $exception->getMessage(),
            );
        }

        config()->set('app.key', 'base64:%%%');
        config()->set('app.previous_keys', []);

        $this->expectException(NotificationCryptographicException::class);
        (new NotificationKeyRing)->all();
    }

    public function test_invalid_previous_key_fails_closed(): void
    {
        config()->set('app.key', $this->encodedKey('d'));
        config()->set('app.previous_keys', ['base64:%%%']);

        try {
            (new NotificationKeyRing)->all();
            $this->fail('Une clé précédente invalide doit rendre le trousseau indisponible.');
        } catch (NotificationCryptographicException $exception) {
            $this->assertSame(NotificationCryptographicFailure::KeyUnavailable, $exception->failure);
        }
    }
}
