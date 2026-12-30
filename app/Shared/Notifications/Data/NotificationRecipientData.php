<?php

namespace App\Shared\Notifications\Data;

use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;

final readonly class NotificationRecipientData
{
    public function __construct(
        public int $userId,
    ) {
        if ($userId < 1) {
            throw new InvalidNotificationRequestException(
                'L\'identifiant utilisateur destinataire doit être un entier positif.',
            );
        }
    }
}
