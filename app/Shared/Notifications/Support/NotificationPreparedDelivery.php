<?php

namespace App\Shared\Notifications\Support;

use App\Models\User;

/**
 * Destinataire résolu avant le marqueur d'exécution et réutilisé par le canal.
 */
final readonly class NotificationPreparedDelivery
{
    public function __construct(
        public User $recipient,
        public NotificationDecryptedPayload $payload,
    ) {}
}
