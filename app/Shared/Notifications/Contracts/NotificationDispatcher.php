<?php

namespace App\Shared\Notifications\Contracts;

use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use App\Shared\Notifications\Exceptions\NotificationIdempotencyConflictException;
use App\Shared\Notifications\Exceptions\NotificationProducerNotAllowedException;
use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;

/**
 * Point d'entrée public unique du service transverse de notifications.
 *
 * Les domaines producteurs demandent une distribution sans dépendre des
 * canaux Laravel, des jobs, des modèles internes ou du registre technique.
 */
interface NotificationDispatcher
{
    /**
     * Accepte une demande de distribution idempotente par domaine producteur.
     *
     * @throws InvalidNotificationRequestException
     * @throws NotificationProducerNotAllowedException
     * @throws NotificationRecipientUnavailableException
     * @throws NotificationChannelUnavailableException
     * @throws NotificationIdempotencyConflictException
     */
    public function dispatch(NotificationRequestData $request): NotificationRequestResultData;
}
