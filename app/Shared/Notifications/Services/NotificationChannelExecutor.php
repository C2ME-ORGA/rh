<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Channels\NotificationMessage;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Support\NotificationDecryptedPayload;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationExecutionResult;
use App\Shared\Notifications\Support\NotificationPreparedDelivery;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use App\Shared\Notifications\Support\NotificationTransportTrace;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Prépare le destinataire puis exécute le canal de manière synchrone.
 */
final class NotificationChannelExecutor
{
    public function __construct(
        private readonly NotificationRecipientResolver $recipientResolver,
    ) {}

    public function prepare(NotificationDecryptedPayload $payload): NotificationPreparedDelivery
    {
        $recipient = $this->recipientResolver->resolveUser($payload->recipient);

        return new NotificationPreparedDelivery($recipient, $payload);
    }

    public function execute(
        NotificationDistributionClaim $claim,
        NotificationPreparedDelivery $prepared,
    ): NotificationExecutionResult {
        $payload = $prepared->payload;
        $trace = new NotificationTransportTrace;
        $notification = new NotificationMessage(
            notificationType: $payload->notificationType,
            content: $payload->content,
            distributionId: $claim->distributionId,
            attemptId: $claim->attemptId,
            claimToken: $claim->claimToken,
            attemptNumber: $claim->attemptNumber,
            transportTrace: $trace,
        );

        if ($claim->channel === NotificationChannel::Email) {
            $this->sendEmail($payload, $notification);

            return new NotificationExecutionResult($trace->providerReference());
        }

        $this->sendInternal($prepared, $notification);

        return new NotificationExecutionResult($claim->attemptId);
    }

    private function sendInternal(
        NotificationPreparedDelivery $prepared,
        NotificationMessage $notification,
    ): void {
        Notification::sendNow($prepared->recipient, $notification, ['database']);
    }

    private function sendEmail(
        NotificationDecryptedPayload $payload,
        NotificationMessage $notification,
    ): void {
        if ($payload->recipientEmail === null) {
            throw new RuntimeException('Adresse e-mail de distribution indisponible.');
        }

        $notifiable = (new AnonymousNotifiable)->route('mail', $payload->recipientEmail);

        Notification::sendNow($notifiable, $notification, ['mail']);
    }
}
