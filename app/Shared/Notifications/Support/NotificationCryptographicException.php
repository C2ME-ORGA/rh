<?php

namespace App\Shared\Notifications\Support;

use RuntimeException;

final class NotificationCryptographicException extends RuntimeException
{
    private function __construct(
        public readonly NotificationCryptographicFailure $failure,
    ) {
        parent::__construct($failure->publicMessage());
    }

    public static function forFailure(NotificationCryptographicFailure $failure): self
    {
        return new self($failure);
    }

    public static function keyUnavailable(): self
    {
        return new self(NotificationCryptographicFailure::KeyUnavailable);
    }

    public static function encryptionFailed(): self
    {
        return new self(NotificationCryptographicFailure::EncryptionFailed);
    }

    public static function decryptionFailed(): self
    {
        return new self(NotificationCryptographicFailure::DecryptionFailed);
    }

    public static function invalidEnvelope(): self
    {
        return new self(NotificationCryptographicFailure::InvalidEnvelope);
    }

    public static function fingerprintVerificationFailed(): self
    {
        return new self(NotificationCryptographicFailure::FingerprintVerificationFailed);
    }
}
