<?php

namespace App\Shared\Notifications\Support;

use RuntimeException;

final class NotificationProcessingException extends RuntimeException
{
    public const string CODE_EXECUTION_FENCED = 'execution_fenced';

    private function __construct(
        public readonly NotificationFailureCategory $category,
        public readonly string $failureCode,
        public readonly bool $retryable,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function payloadDecryptionFailed(): self
    {
        return new self(
            category: NotificationFailureCategory::Internal,
            failureCode: 'payload_decryption_failed',
            retryable: false,
            message: 'Le déchiffrement de la notification est indisponible.',
        );
    }

    public static function payloadInvalid(): self
    {
        return new self(
            category: NotificationFailureCategory::Internal,
            failureCode: 'payload_invalid',
            retryable: false,
            message: 'Le contenu technique de la notification est invalide.',
        );
    }

    public static function registryUnavailable(): self
    {
        return new self(
            category: NotificationFailureCategory::Internal,
            failureCode: 'registry_unavailable',
            retryable: true,
            message: 'Le registre de notifications est temporairement indisponible.',
        );
    }

    public static function persistenceUnavailable(): self
    {
        return new self(
            category: NotificationFailureCategory::Internal,
            failureCode: 'persistence_unavailable',
            retryable: true,
            message: 'Le traitement de la notification est temporairement indisponible.',
        );
    }

    public static function executionFenced(): self
    {
        return new self(
            category: NotificationFailureCategory::Internal,
            failureCode: self::CODE_EXECUTION_FENCED,
            retryable: false,
            message: 'La revendication de la notification n’est plus active.',
        );
    }

    public static function idempotencyConflict(): self
    {
        return new self(
            category: NotificationFailureCategory::Internal,
            failureCode: 'internal_idempotency_conflict',
            retryable: false,
            message: 'L’état interne de la notification est incohérent.',
        );
    }
}
