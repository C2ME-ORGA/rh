<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationExecutionPhase;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationFailureClassification;
use App\Shared\Notifications\Support\NotificationProcessingException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\TimeoutExceededException;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * Classe les erreurs sans interpréter les messages bruts des exceptions.
 */
final class NotificationFailureClassifier
{
    public function classify(
        Throwable $exception,
        NotificationExecutionPhase $phase,
    ): NotificationFailureClassification {
        if ($exception instanceof NotificationProcessingException) {
            return new NotificationFailureClassification(
                category: $exception->category,
                code: $exception->failureCode,
                message: $exception->getMessage(),
                retryable: $exception->retryable,
            );
        }

        if ($exception instanceof NotificationRecipientUnavailableException) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Definitive,
                code: 'recipient_unavailable',
                message: 'Le destinataire de la notification est indisponible.',
                retryable: false,
            );
        }

        if ($exception instanceof NotificationChannelUnavailableException) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Definitive,
                code: 'channel_unavailable',
                message: 'Le canal de notification est indisponible.',
                retryable: false,
            );
        }

        if ($exception instanceof InvalidNotificationRequestException) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Definitive,
                code: 'invalid_request',
                message: 'La demande de notification est invalide.',
                retryable: false,
            );
        }

        if ($exception instanceof NotificationCryptographicException) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Internal,
                code: 'cryptographic_failure',
                message: 'Le traitement cryptographique de la notification est indisponible.',
                retryable: false,
            );
        }

        if ($exception instanceof HttpTransportException) {
            return $this->classifyHttpTransport($exception);
        }

        if ($exception instanceof UnexpectedResponseException) {
            return $this->classifyUnexpectedResponse($exception);
        }

        if ($exception instanceof TransportExceptionInterface) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Uncertain,
                code: 'transport_ambiguous',
                message: 'L’issue de l’envoi de la notification est indéterminée.',
                retryable: false,
            );
        }

        if ($exception instanceof TimeoutExceededException) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Uncertain,
                code: 'worker_timeout',
                message: 'Le traitement de la notification a dépassé son délai.',
                retryable: false,
            );
        }

        if (
            $exception instanceof DeadlockException
            || $exception instanceof LostConnectionException
            || $exception instanceof QueryException
        ) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Internal,
                code: 'persistence_failure',
                message: 'Le stockage de la notification est indisponible.',
                retryable: $phase === NotificationExecutionPhase::BeforeExecution,
            );
        }

        return new NotificationFailureClassification(
            category: NotificationFailureCategory::Uncertain,
            code: 'unknown_delivery_error',
            message: 'L’issue de l’envoi de la notification est indéterminée.',
            retryable: false,
        );
    }

    private function classifyHttpTransport(HttpTransportException $exception): NotificationFailureClassification
    {
        return new NotificationFailureClassification(
            category: NotificationFailureCategory::Uncertain,
            code: 'http_ambiguous',
            message: 'L’issue de l’envoi de la notification est indéterminée.',
            retryable: false,
        );
    }

    private function classifyUnexpectedResponse(UnexpectedResponseException $exception): NotificationFailureClassification
    {
        $code = (int) $exception->getCode();

        if ($code >= 400 && $code <= 499) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Temporary,
                code: 'smtp_temporary_'.$code,
                message: 'Le transport a refusé temporairement l’envoi.',
                retryable: true,
            );
        }

        if ($code >= 500 && $code <= 599) {
            return new NotificationFailureClassification(
                category: NotificationFailureCategory::Definitive,
                code: 'smtp_permanent_'.$code,
                message: 'Le transport a refusé définitivement l’envoi.',
                retryable: false,
            );
        }

        return new NotificationFailureClassification(
            category: NotificationFailureCategory::Uncertain,
            code: 'smtp_ambiguous',
            message: 'L’issue de l’envoi de la notification est indéterminée.',
            retryable: false,
        );
    }
}
