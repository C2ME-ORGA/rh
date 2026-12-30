<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use App\Shared\Notifications\Support\NotificationProducerValidator;

/**
 * Implémentation Laravel du contrat public.
 *
 * Le LOT 1 porte le socle et le contrat. Les canaux, la persistance et
 * l'orchestration différée seront ajoutés dans les lots suivants. Tant
 * qu'aucun canal n'est livré, aucune demande n'est présentée comme acceptée.
 */
final class LaravelNotificationDispatcher implements NotificationDispatcher
{
    public function __construct(
        private readonly NotificationProducerValidator $producerValidator,
    ) {}

    public function dispatch(NotificationRequestData $request): NotificationRequestResultData
    {
        $this->producerValidator->assertAllowed($request->producer);

        throw NotificationChannelUnavailableException::forChannels($request->channels);
    }
}
