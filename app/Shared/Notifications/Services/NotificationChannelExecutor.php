<?php

namespace App\Shared\Notifications\Services;

use App\Models\User;
use App\Shared\Notifications\Channels\NotificationMessage;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Support\NotificationDecryptedPayload;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Exécute le canal d'une distribution de manière synchrone dans le worker.
 */
final class NotificationChannelExecutor
{
    public function __construct(
        private readonly NotificationRecipientResolver $recipientResolver,
    ) {}

    public function execute(
        NotificationDistributionClaim $claim,
        NotificationDecryptedPayload $payload,
    ): void {
        $recipient = $this->recipientResolver->resolveUser($payload->recipient);
        $notification = new NotificationMessage(
            notificationType: $payload->notificationType,
            content: $payload->content,
        );

        if ($claim->channel === NotificationChannel::Email) {
            $this->sendEmail($payload, $notification);

            return;
        }

        $this->sendInternal($recipient, $notification);
    }

    private function sendInternal(User $recipient, NotificationMessage $notification): void
    {
        Notification::sendNow($recipient, $notification, ['database']);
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
