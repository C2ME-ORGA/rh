<?php

namespace App\Shared\Notifications\Support;

final class NotificationKeyRing
{
    private const string KEY_ID_CONTEXT = 'RH-C2ME-NOTIFICATIONS/v1/key-id';

    private const string HKDF_SALT = 'RH-C2ME-NOTIFICATIONS/v1';

    private const string HKDF_INFO_FINGERPRINT = 'request-fingerprint';

    private const string HKDF_INFO_IDEMPOTENCY = 'idempotency-key-hash';

    /**
     * @return list<NotificationKey>
     */
    public function all(): array
    {
        $keys = [];

        foreach ($this->configuredRawKeys() as $rawKey) {
            $keyId = hash('sha256', self::KEY_ID_CONTEXT.'|'.$rawKey);

            if (isset($keys[$keyId])) {
                continue;
            }

            $keys[$keyId] = new NotificationKey(
                id: $keyId,
                fingerprintKey: hash_hkdf(
                    'sha256',
                    $rawKey,
                    32,
                    self::HKDF_INFO_FINGERPRINT,
                    self::HKDF_SALT,
                ),
                idempotencyKeyHashKey: hash_hkdf(
                    'sha256',
                    $rawKey,
                    32,
                    self::HKDF_INFO_IDEMPOTENCY,
                    self::HKDF_SALT,
                ),
            );
        }

        if ($keys === []) {
            throw NotificationCryptographicException::keyUnavailable();
        }

        return array_values($keys);
    }

    public function current(): NotificationKey
    {
        return $this->all()[0];
    }

    public function findById(string $keyId): ?NotificationKey
    {
        if ($keyId === '') {
            return null;
        }

        foreach ($this->all() as $key) {
            if (hash_equals($key->id, $keyId)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function configuredRawKeys(): array
    {
        $expectedLength = $this->expectedKeyLength();
        $rawKeys = [];
        $current = $this->decodeConfiguredKey(config('app.key'), $expectedLength);

        if ($current === null) {
            throw NotificationCryptographicException::keyUnavailable();
        }

        $rawKeys[] = $current;

        $previous = config('app.previous_keys', []);

        if (! is_array($previous)) {
            throw NotificationCryptographicException::keyUnavailable();
        }

        foreach ($previous as $key) {
            $decoded = $this->decodeConfiguredKey($key, $expectedLength);

            if ($decoded === null) {
                throw NotificationCryptographicException::keyUnavailable();
            }

            $rawKeys[] = $decoded;
        }

        return $rawKeys;
    }

    private function expectedKeyLength(): int
    {
        $cipher = config('app.cipher', 'AES-256-CBC');

        if (! is_string($cipher)) {
            throw NotificationCryptographicException::keyUnavailable();
        }

        return match (strtolower($cipher)) {
            'aes-128-cbc', 'aes-128-gcm' => 16,
            'aes-256-cbc', 'aes-256-gcm' => 32,
            default => throw NotificationCryptographicException::keyUnavailable(),
        };
    }

    private function decodeConfiguredKey(mixed $value, int $expectedLength): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);

            if ($decoded === false || $decoded === '') {
                return null;
            }

            $value = $decoded;
        }

        return strlen($value) === $expectedLength ? $value : null;
    }
}
