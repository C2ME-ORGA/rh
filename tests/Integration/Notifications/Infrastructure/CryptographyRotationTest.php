<?php

namespace Tests\Integration\Notifications\Infrastructure;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationIdempotencyConflictException;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationCryptographicFailure;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Infrastructure\InfrastructureEnvironment;

final class CryptographyRotationTest extends NotificationInfrastructureTestCase
{
    public function test_e23_new_payload_is_encrypted_with_versioned_envelope_and_no_plaintext(): void
    {
        $cipher = app(NotificationPayloadCipher::class);
        $payload = [
            'title' => 'Titre chiffré E-23',
            'body' => 'Corps confidentiel E-23',
            'action_label' => null,
            'action_url' => null,
        ];
        $envelope = $cipher->encrypt($payload);
        $decoded = json_decode($envelope, true, 32, JSON_THROW_ON_ERROR);

        $this->assertSame(NotificationPayloadCipher::FORMAT, $decoded['format'] ?? null);
        $this->assertSame(NotificationPayloadCipher::VERSION, $decoded['version'] ?? null);
        $this->assertIsString($decoded['ciphertext'] ?? null);
        $this->assertStringNotContainsString('Titre chiffré E-23', $envelope);
        $this->assertStringNotContainsString('Corps confidentiel E-23', $envelope);
        $this->assertSame($payload, $cipher->decrypt($envelope));

        $this->reportInfrastructure(
            'E-23',
            [
                'envelope_format' => NotificationPayloadCipher::FORMAT,
                'envelope_version' => NotificationPayloadCipher::VERSION,
                'plaintext_exposed' => false,
            ],
            [
                'envelope_is_versioned' => true,
                'ciphertext_contains_no_plaintext' => true,
                'decryption_round_trip_succeeded' => true,
            ],
        );
    }

    public function test_e24_historical_payload_is_decrypted_with_previous_test_key(): void
    {
        $this->configureTemporaryEncryption('A');
        $historical = app(NotificationPayloadCipher::class)->encrypt(['title' => 'Historique E-24']);
        $oldKeyId = (new NotificationKeyRing)->current()->id;

        $this->configureTemporaryEncryption('B', ['A']);
        $ring = new NotificationKeyRing;
        $this->assertSame(['title' => 'Historique E-24'], app(NotificationPayloadCipher::class)->decrypt($historical));
        $this->assertNotNull($ring->findById($oldKeyId));
        $this->assertNotSame($oldKeyId, $ring->current()->id);

        $this->reportInfrastructure(
            'E-24',
            ['historical_key_resolved' => true, 'decryption_round_trip' => true],
            [
                'historical_payload_decrypted_with_previous_key' => true,
                'current_key_differs_from_historical_key' => true,
            ],
        );
    }

    public function test_e25_replacing_primary_key_encrypts_new_payload_and_keeps_old_readable(): void
    {
        $this->configureTemporaryEncryption('A');
        $oldCipher = app(NotificationPayloadCipher::class);
        $oldEnvelope = $oldCipher->encrypt(['value' => 'old']);
        $oldKeyId = (new NotificationKeyRing)->current()->id;

        $this->configureTemporaryEncryption('B', ['A']);
        $newCipher = app(NotificationPayloadCipher::class);
        $newEnvelope = $newCipher->encrypt(['value' => 'new']);
        $newKeyId = (new NotificationKeyRing)->current()->id;

        $this->assertNotSame($oldEnvelope, $newEnvelope);
        $this->assertSame(['value' => 'new'], $newCipher->decrypt($newEnvelope));
        $this->assertSame(['value' => 'old'], $newCipher->decrypt($oldEnvelope));
        $this->assertNotSame($oldKeyId, $newKeyId);
        $this->assertNotNull((new NotificationKeyRing)->findById($oldKeyId));

        $this->reportInfrastructure(
            'E-25',
            ['new_ciphertext_differs' => true, 'previous_key_resolved' => true],
            [
                'new_payload_uses_new_primary_key' => true,
                'historical_payload_remains_readable' => true,
            ],
        );
    }

    public function test_e26_multiple_previous_keys_are_resolved_explicitly(): void
    {
        $envelopes = [];

        foreach (['A', 'B', 'C'] as $byte) {
            $this->configureTemporaryEncryption($byte);
            $envelopes[$byte] = app(NotificationPayloadCipher::class)->encrypt(['key' => $byte]);
        }

        $this->configureTemporaryEncryption('D', ['C', 'B', 'A']);
        $ring = new NotificationKeyRing;
        $keys = $ring->all();
        $cipher = app(NotificationPayloadCipher::class);

        $this->assertCount(4, $keys);
        foreach ($envelopes as $byte => $envelope) {
            $this->assertSame(['key' => $byte], $cipher->decrypt($envelope));
        }

        $this->reportInfrastructure(
            'E-26',
            ['key_ring_size' => count($keys), 'historical_envelopes_decrypted' => 3],
            [
                'explicit_previous_key_ring_loaded' => true,
                'all_historical_keys_decrypted_their_payload' => true,
            ],
        );
    }

    public function test_e27_missing_previous_key_fails_closed_without_plaintext_fallback(): void
    {
        $recipient = $this->createSyntheticRecipient('crypto-missing');
        $request = $this->notificationRequest($recipient->id, [NotificationChannel::Internal], 'e27-'.Str::uuid());
        $result = app(NotificationRegistry::class)->register($request, null);
        $requestId = $result->requestId;
        $rawPayload = (string) DB::table('notification_requests')->where('id', $requestId)->value('content_payload');
        $this->assertStringNotContainsString('Notification E synthétique', $rawPayload);

        $this->configureTemporaryEncryption('F', []);
        $decryptionFailure = null;

        try {
            app(NotificationPayloadCipher::class)->decrypt($rawPayload);
        } catch (NotificationCryptographicException $exception) {
            $decryptionFailure = $exception->failure->value;
        }

        $this->assertSame(NotificationCryptographicFailure::DecryptionFailed->value, $decryptionFailure);
        $this->assertSame($rawPayload, DB::table('notification_requests')->where('id', $requestId)->value('content_payload'));

        $replayFailure = null;

        try {
            app(NotificationRegistry::class)->register($request, null);
        } catch (NotificationCryptographicException $exception) {
            $replayFailure = $exception->failure->value;
        } catch (RuntimeException) {
            $replayFailure = 'runtime_failure';
        }

        $this->assertNotNull($replayFailure);
        $this->assertSame(1, DB::table('notification_requests')->count());
        $this->assertSame(1, DB::table('notification_distributions')->count());

        $this->reportInfrastructure(
            'E-27',
            [
                'decryption_failure' => $decryptionFailure,
                'replay_failure' => $replayFailure,
                'requests_after_replay' => 1,
            ],
            [
                'missing_historical_key_failed_closed' => true,
                'no_plaintext_fallback_or_duplicate_created' => true,
            ],
        );
    }

    public function test_e28_malformed_key_fails_atomically_without_persisting_request(): void
    {
        $recipient = $this->createSyntheticRecipient('crypto-malformed');
        $this->configureTemporaryEncryptionKeys('base64:not-a-valid-key', []);
        $keyFailure = null;

        try {
            (new NotificationKeyRing)->all();
        } catch (NotificationCryptographicException $exception) {
            $keyFailure = $exception->failure->value;
        }

        $this->assertSame(NotificationCryptographicFailure::KeyUnavailable->value, $keyFailure);

        $dispatchFailure = null;

        try {
            $this->dispatch($this->notificationRequest($recipient->id, [NotificationChannel::Internal], 'e28-'.Str::uuid()));
        } catch (RuntimeException $exception) {
            $dispatchFailure = $exception->getMessage();
        }

        $this->assertSame('Le chiffrement des notifications est indisponible.', $dispatchFailure);
        $this->assertSame(0, DB::table('notification_requests')->count());
        $this->assertSame(0, DB::table('notification_distributions')->count());

        $this->configureTemporaryEncryption('E', []);
        $this->configureTemporaryEncryptionKeys(
            InfrastructureEnvironment::testAppKey('E'),
            ['base64:%%%'],
        );
        $previousFailure = null;
        try {
            (new NotificationKeyRing)->all();
        } catch (NotificationCryptographicException $exception) {
            $previousFailure = $exception->failure->value;
        }
        $this->assertSame(NotificationCryptographicFailure::KeyUnavailable->value, $previousFailure);

        $this->reportInfrastructure(
            'E-28',
            [
                'key_failure' => $keyFailure,
                'dispatch_failure' => $dispatchFailure,
                'previous_key_failure' => $previousFailure,
            ],
            [
                'malformed_current_key_rejected' => true,
                'malformed_previous_key_rejected' => true,
                'no_request_persisted_in_degraded_state' => true,
            ],
        );
    }

    public function test_e29_unknown_envelope_version_is_rejected_explicitly(): void
    {
        $cipher = app(NotificationPayloadCipher::class);
        $valid = $cipher->encrypt(['value' => 'unsupported-version']);
        $envelope = json_decode($valid, true, 32, JSON_THROW_ON_ERROR);
        $envelope['version'] = 999;
        $unknown = json_encode($envelope, JSON_THROW_ON_ERROR);
        $failure = null;

        try {
            $cipher->decrypt($unknown);
        } catch (NotificationCryptographicException $exception) {
            $failure = $exception->failure->value;
        }

        $this->assertSame(NotificationCryptographicFailure::InvalidEnvelope->value, $failure);
        $this->assertStringNotContainsString('unsupported-version', $unknown);

        $this->reportInfrastructure(
            'E-29',
            ['envelope_version_tested' => 999, 'failure' => $failure],
            [
                'unknown_envelope_version_rejected' => true,
                'no_improvised_decryption' => true,
            ],
        );
    }

    public function test_e30_corrupted_payload_fails_closed_without_wrong_plaintext(): void
    {
        $cipher = app(NotificationPayloadCipher::class);
        $valid = $cipher->encrypt(['value' => 'corruption-target']);
        $envelope = json_decode($valid, true, 32, JSON_THROW_ON_ERROR);
        $envelope['ciphertext'] = base64_encode(str_repeat('corrupted-byte', 8));
        $corrupted = json_encode($envelope, JSON_THROW_ON_ERROR);
        $failure = null;

        try {
            $cipher->decrypt($corrupted);
        } catch (NotificationCryptographicException $exception) {
            $failure = $exception->failure->value;
        }

        $this->assertSame(NotificationCryptographicFailure::DecryptionFailed->value, $failure);

        $malformedFailure = null;
        try {
            $cipher->decrypt('{"format":"c2me-notification-payload","version":1}');
        } catch (NotificationCryptographicException $exception) {
            $malformedFailure = $exception->failure->value;
        }
        $this->assertSame(NotificationCryptographicFailure::InvalidEnvelope->value, $malformedFailure);

        $this->reportInfrastructure(
            'E-30',
            ['corrupt_failure' => $failure, 'malformed_failure' => $malformedFailure],
            [
                'corrupted_ciphertext_failed_closed' => true,
                'no_incorrect_plaintext_returned' => true,
            ],
        );
    }

    public function test_e31_fingerprint_and_idempotency_survive_key_rotation(): void
    {
        $this->configureTemporaryEncryption('A');
        $recipient = $this->createSyntheticRecipient('crypto-rotation-registry');
        $key = 'e31-'.Str::uuid();
        $request = $this->notificationRequest($recipient->id, [NotificationChannel::Internal], $key, 'Titre rotation E-31');
        $first = app(NotificationRegistry::class)->register($request, null);
        $stored = DB::table('notification_requests')->where('id', $first->requestId)->first();
        $rawBefore = (string) $stored->content_payload;
        $fingerprintBefore = (string) $stored->fingerprint;
        $keyIdBefore = (string) $stored->key_id;

        $this->configureTemporaryEncryption('B', ['A']);
        $existing = app(NotificationRegistry::class)->register($request, null);
        $conflict = false;

        try {
            app(NotificationRegistry::class)->register(
                $this->notificationRequest($recipient->id, [NotificationChannel::Internal], $key, 'Titre rotation E-31 différent'),
                null,
            );
        } catch (NotificationIdempotencyConflictException) {
            $conflict = true;
        }

        $after = DB::table('notification_requests')->where('id', $first->requestId)->first();
        $this->assertSame('existing', $existing->outcome->value);
        $this->assertSame($first->requestId, $existing->requestId);
        $this->assertTrue($conflict);
        $this->assertSame(1, DB::table('notification_requests')->count());
        $this->assertSame(1, DB::table('notification_distributions')->count());
        $this->assertSame($fingerprintBefore, (string) $after->fingerprint);
        $this->assertSame($keyIdBefore, (string) $after->key_id);
        $this->assertSame($rawBefore, (string) $after->content_payload);
        $this->assertSame(
            ['title' => 'Titre rotation E-31', 'body' => 'Contenu synthétique de test d’infrastructure.', 'action_label' => null, 'action_url' => null],
            app(NotificationPayloadCipher::class)->decrypt((string) $after->content_payload),
        );

        $this->reportInfrastructure(
            'E-31',
            [
                'first_outcome' => 'accepted',
                'replay_outcome' => $existing->outcome->value,
                'conflict_reported' => $conflict,
                'requests' => 1,
                'distributions' => 1,
            ],
            [
                'idempotency_was_preserved_after_rotation' => true,
                'fingerprint_was_unchanged' => true,
                'no_duplicate_request_created' => true,
            ],
        );
    }

    public function test_e32_new_request_after_rotation_uses_new_key_while_old_data_remains_readable(): void
    {
        $this->configureTemporaryEncryption('A');
        $recipient = $this->createSyntheticRecipient('crypto-after-rotation');
        $oldResult = app(NotificationRegistry::class)->register(
            $this->notificationRequest($recipient->id, [NotificationChannel::Internal], 'e32-old-'.Str::uuid(), 'Ancien payload E-32'),
            null,
        );
        $oldRow = DB::table('notification_requests')->where('id', $oldResult->requestId)->first();
        $oldKeyId = (string) $oldRow->key_id;
        $oldCiphertext = (string) $oldRow->content_payload;

        $this->configureTemporaryEncryption('B', ['A']);
        $newResult = app(NotificationRegistry::class)->register(
            $this->notificationRequest($recipient->id, [NotificationChannel::Internal], 'e32-new-'.Str::uuid(), 'Nouveau payload E-32'),
            null,
        );
        $newRow = DB::table('notification_requests')->where('id', $newResult->requestId)->first();
        $newKeyId = (string) $newRow->key_id;
        $cipher = app(NotificationPayloadCipher::class);

        $this->assertNotSame($oldKeyId, $newKeyId);
        $this->assertSame((new NotificationKeyRing)->current()->id, $newKeyId);
        $this->assertNotSame($oldCiphertext, (string) $newRow->content_payload);
        $this->assertSame(
            ['title' => 'Nouveau payload E-32', 'body' => 'Contenu synthétique de test d’infrastructure.', 'action_label' => null, 'action_url' => null],
            $cipher->decrypt((string) $newRow->content_payload),
        );
        $this->assertSame(
            ['title' => 'Ancien payload E-32', 'body' => 'Contenu synthétique de test d’infrastructure.', 'action_label' => null, 'action_url' => null],
            $cipher->decrypt($oldCiphertext),
        );
        $this->assertStringNotContainsString('Nouveau payload E-32', (string) $newRow->content_payload);

        $this->reportInfrastructure(
            'E-32',
            [
                'requests' => 2,
                'new_key_id_equals_current' => true,
                'old_key_id_differs' => true,
                'new_payload_encrypted' => true,
                'old_payload_still_readable' => true,
            ],
            [
                'new_request_used_current_key' => true,
                'historical_request_remains_readable_with_previous_key' => true,
            ],
        );
    }
}
