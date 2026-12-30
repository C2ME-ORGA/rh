<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;
use App\Shared\Notifications\Models\NotificationRequest;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationDecryptedPayload;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationProcessingException;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Recharge et déchiffre les données d'une distribution dans le worker.
 */
final class NotificationPayloadLoader
{
    public function __construct(
        private readonly NotificationPayloadCipher $cipher,
        private readonly NotificationRecipientResolver $recipientResolver,
    ) {}

    public function load(NotificationDistributionClaim $claim): NotificationDecryptedPayload
    {
        try {
            $request = NotificationRequest::query()->find($claim->notificationRequestId);
        } catch (DeadlockException|LostConnectionException|QueryException) {
            throw NotificationProcessingException::registryUnavailable();
        } catch (Throwable) {
            throw NotificationProcessingException::registryUnavailable();
        }

        if (! $request instanceof NotificationRequest) {
            throw NotificationProcessingException::payloadInvalid();
        }

        try {
            $recipientPayload = $this->cipher->decrypt($request->recipient_payload);
            $contentPayload = $this->cipher->decrypt($request->content_payload);
        } catch (NotificationCryptographicException) {
            throw NotificationProcessingException::payloadDecryptionFailed();
        } catch (Throwable) {
            throw NotificationProcessingException::payloadDecryptionFailed();
        }

        try {
            $recipientType = $recipientPayload['type'] ?? null;
            $userId = $recipientPayload['id'] ?? null;

            if ($recipientType !== 'user' || ! is_int($userId) || $userId < 1) {
                throw NotificationProcessingException::payloadInvalid();
            }

            $recipient = new NotificationRecipientData($userId);
            $recipientEmail = null;

            if ($claim->channel === NotificationChannel::Email) {
                $rawEmail = $recipientPayload['email'] ?? null;

                if (! is_string($rawEmail)) {
                    throw NotificationProcessingException::payloadInvalid();
                }

                $recipientEmail = $this->recipientResolver->normalizeEmailAddress($rawEmail);
            }

            if (
                ! array_key_exists('title', $contentPayload)
                || ! array_key_exists('body', $contentPayload)
                || ! array_key_exists('action_label', $contentPayload)
                || ! array_key_exists('action_url', $contentPayload)
            ) {
                throw NotificationProcessingException::payloadInvalid();
            }

            $title = $contentPayload['title'];
            $body = $contentPayload['body'];
            $actionLabel = $contentPayload['action_label'];
            $actionUrl = $contentPayload['action_url'];

            if (
                ! is_string($title)
                || ! is_string($body)
                || ($actionLabel !== null && ! is_string($actionLabel))
                || ($actionUrl !== null && ! is_string($actionUrl))
            ) {
                throw NotificationProcessingException::payloadInvalid();
            }

            $content = new NotificationContentData(
                title: $title,
                body: $body,
                actionLabel: $actionLabel,
                actionUrl: $actionUrl,
            );

            return new NotificationDecryptedPayload(
                recipient: $recipient,
                notificationType: $request->notification_type,
                content: $content,
                recipientEmail: $recipientEmail,
            );
        } catch (NotificationProcessingException|NotificationRecipientUnavailableException $exception) {
            throw $exception;
        } catch (InvalidNotificationRequestException) {
            throw NotificationProcessingException::payloadInvalid();
        } catch (Throwable) {
            throw NotificationProcessingException::payloadInvalid();
        }
    }
}
