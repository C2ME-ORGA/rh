<?php

namespace App\Shared\Notifications\Support;

enum NotificationCryptographicFailure: string
{
    case KeyUnavailable = 'key_unavailable';
    case EncryptionFailed = 'encryption_failed';
    case DecryptionFailed = 'decryption_failed';
    case InvalidEnvelope = 'invalid_envelope';
    case FingerprintVerificationFailed = 'fingerprint_verification_failed';

    public function publicMessage(): string
    {
        return match ($this) {
            self::FingerprintVerificationFailed => 'La vérification d’idempotence de la notification est indisponible.',
            self::EncryptionFailed,
            self::KeyUnavailable => 'Le chiffrement des notifications est indisponible.',
            self::DecryptionFailed,
            self::InvalidEnvelope => 'Le déchiffrement des notifications est indisponible.',
        };
    }
}
