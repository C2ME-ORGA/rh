<?php

namespace App\Shared\Notifications\Services;

use App\Models\User;
use App\Shared\Notifications\Channels\NotificationMessage;
use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Support\NotificationChannelAvailability;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationProducerValidator;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Implémentation Laravel du contrat public de distribution.
 *
 * Le sous-lot 1 persiste la demande et ses distributions dans le registre
 * technique, garantit l'idempotence et chiffre les données sensibles. La
 * distribution native Laravel reste planifiée après commit dans cette étape
 * interne ; le traitement technique par job sera introduit au sous-lot 2.
 */
final class LaravelNotificationDispatcher implements NotificationDispatcher
{
    public function __construct(
        private readonly NotificationProducerValidator $producerValidator,
        private readonly NotificationChannelAvailability $channelAvailability,
        private readonly NotificationRecipientResolver $recipientResolver,
        private readonly NotificationRegistry $registry,
    ) {}

    public function dispatch(NotificationRequestData $request): NotificationRequestResultData
    {
        $this->producerValidator->assertAllowed($request->producer);
        $this->channelAvailability->assertAvailable($request->channels);

        $recipient = $this->recipientResolver->resolveUser($request->recipient);
        $normalizedEmail = null;

        if (in_array(NotificationChannel::Email, $request->channels, true)) {
            $normalizedEmail = $this->recipientResolver->resolveEmailAddress($recipient);
        }

        try {
            $result = $this->registry->register($request, $normalizedEmail);
        } catch (NotificationCryptographicException $exception) {
            throw new RuntimeException($exception->failure->publicMessage());
        }

        if ($result->outcome === NotificationRequestOutcome::Accepted) {
            $notification = new NotificationMessage($request);
            $this->dispatchAfterCommit($recipient, $notification);
        }

        return $result;
    }

    private function dispatchAfterCommit(User $recipient, NotificationMessage $notification): void
    {
        DB::afterCommit(static function () use ($recipient, $notification): void {
            try {
                $recipient->notify($notification);
            } catch (Throwable) {
                throw new RuntimeException('La distribution de la notification a échoué.');
            }
        });
    }
}
