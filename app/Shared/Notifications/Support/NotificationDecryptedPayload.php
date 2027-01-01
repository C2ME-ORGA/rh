<?php

namespace App\Shared\Notifications\Support;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationRecipientData;

/**
 * Données déchiffrées uniquement en mémoire pendant le traitement d'un worker.
 */
final readonly class NotificationDecryptedPayload
{
    public function __construct(
        public NotificationRecipientData $recipient,
        public string $notificationType,
        public NotificationContentData $content,
        public ?string $recipientEmail,
    ) {}
}
