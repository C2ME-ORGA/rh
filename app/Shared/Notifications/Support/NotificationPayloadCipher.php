<?php

namespace App\Shared\Notifications\Support;

use Illuminate\Encryption\Encrypter;
use JsonException;
use Throwable;

final class NotificationPayloadCipher
{
    public const string FORMAT = 'c2me-notification-payload';

    public const int VERSION = 1;

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function encrypt(array $payload): string
    {
        try {
            $plaintext = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
            $ciphertext = $this->encrypter()->encryptString($plaintext);
            $envelope = json_encode(
                [
                    'format' => self::FORMAT,
                    'version' => self::VERSION,
                    'ciphertext' => $ciphertext,
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (Throwable) {
            throw NotificationCryptographicException::encryptionFailed();
        }

        return $envelope;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function decrypt(string $value): array
    {
        $ciphertext = $this->decodeEnvelope($value);

        try {
            $plaintext = $this->encrypter()->decryptString($ciphertext);
        } catch (Throwable) {
            throw NotificationCryptographicException::decryptionFailed();
        }

        try {
            $payload = json_decode(
                $plaintext,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        if (! is_array($payload)) {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        return $payload;
    }

    public function isEncryptedEnvelope(string $value): bool
    {
        try {
            $this->decodeEnvelope($value);

            return true;
        } catch (NotificationCryptographicException) {
            return false;
        }
    }

    public function looksLikeEncryptedEnvelope(string $value): bool
    {
        try {
            $decoded = json_decode(
                $value,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            return false;
        }

        if (! is_array($decoded)) {
            return false;
        }

        return ($decoded['format'] ?? null) === self::FORMAT
            || array_key_exists('ciphertext', $decoded);
    }

    private function decodeEnvelope(string $value): string
    {
        if (trim($value) === '') {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        try {
            $envelope = json_decode(
                $value,
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        if (
            ! is_array($envelope)
            || count($envelope) !== 3
            || ($envelope['format'] ?? null) !== self::FORMAT
            || ($envelope['version'] ?? null) !== self::VERSION
            || ! is_string($envelope['ciphertext'] ?? null)
            || $envelope['ciphertext'] === ''
        ) {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        return $envelope['ciphertext'];
    }

    private function encrypter(): Encrypter
    {
        $encrypter = app('encrypter');

        if (! $encrypter instanceof Encrypter) {
            throw NotificationCryptographicException::keyUnavailable();
        }

        return $encrypter;
    }
}
