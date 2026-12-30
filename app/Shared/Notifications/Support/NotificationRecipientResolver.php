<?php

namespace App\Shared\Notifications\Support;

use App\Models\User;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;

/**
 * Résout le destinataire logique à partir de son identifiant utilisateur.
 */
final class NotificationRecipientResolver
{
    /**
     * @throws NotificationRecipientUnavailableException
     */
    public function resolveUser(NotificationRecipientData $recipient): User
    {
        $user = User::query()->find($recipient->userId);

        if (! $user instanceof User) {
            throw new NotificationRecipientUnavailableException(
                'Le destinataire de la notification est indisponible.',
            );
        }

        return $user;
    }

    /**
     * @throws NotificationRecipientUnavailableException
     */
    public function resolveEmailAddress(User $user): string
    {
        $rawEmail = $user->getAttribute('email');

        if (! is_string($rawEmail)) {
            throw new NotificationRecipientUnavailableException(
                'L’adresse e-mail du destinataire est indisponible ou invalide.',
            );
        }

        return $this->normalizeEmailAddress($rawEmail);
    }

    /**
     * @throws NotificationRecipientUnavailableException
     */
    public function normalizeEmailAddress(string $rawEmail): string
    {
        $normalized = strtolower(trim($rawEmail));

        if (
            $normalized === ''
            || strlen($normalized) > 254
            || preg_match('/[\x00-\x20\x7F]/', $normalized) === 1
            || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new NotificationRecipientUnavailableException(
                'L’adresse e-mail du destinataire est indisponible ou invalide.',
            );
        }

        return $normalized;
    }
}
