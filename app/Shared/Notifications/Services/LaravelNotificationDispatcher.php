<?php

namespace App\Shared\Notifications\Services;

use App\Models\User;
use App\Shared\Notifications\Channels\NotificationMessage;
use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationDistributionData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Support\NotificationChannelAvailability;
use App\Shared\Notifications\Support\NotificationProducerValidator;
use App\Shared\Notifications\Support\NotificationRecipientResolver;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Implémentation Laravel du contrat public de distribution.
 *
 * Le LOT 2 rend opérationnels les canaux internes et e-mail via les
 * notifications natives Laravel. La distribution est mise en queue après
 * validation de la transaction métier. Aucun registre persistant, aucune
 * idempotence persistante et aucune reprise ne sont assurés par ce lot.
 */
final class LaravelNotificationDispatcher implements NotificationDispatcher
{
    public function __construct(
        private readonly NotificationProducerValidator $producerValidator,
        private readonly NotificationChannelAvailability $channelAvailability,
        private readonly NotificationRecipientResolver $recipientResolver,
        private readonly NotificationRequestFingerprint $fingerprint,
    ) {}

    public function dispatch(NotificationRequestData $request): NotificationRequestResultData
    {
        $this->producerValidator->assertAllowed($request->producer);
        $this->channelAvailability->assertAvailable($request->channels);

        $recipient = $this->recipientResolver->resolveUser($request->recipient);

        if (in_array(NotificationChannel::Email, $request->channels, true)) {
            $normalizedEmail = $this->recipientResolver->resolveEmailAddress($recipient);

            // LOT 2 : la validité canonique de la demande est contrôlée mais
            // aucune unicité ni déduplication persistante n'est encore assurée.
            $this->fingerprint->canonicalPayload($request, $normalizedEmail);
        }

        $notification = new NotificationMessage($request);

        $this->dispatchAfterCommit($recipient, $notification);

        $now = new DateTimeImmutable;

        $distributions = array_map(
            static fn (NotificationChannel $channel): NotificationDistributionData => new NotificationDistributionData(
                distributionId: (string) Str::uuid(),
                channel: $channel,
                status: NotificationDistributionStatus::Planned,
                attempts: 0,
                createdAt: $now,
            ),
            $request->channels,
        );

        return new NotificationRequestResultData(
            requestId: (string) Str::uuid(),
            outcome: NotificationRequestOutcome::Accepted,
            distributions: $distributions,
        );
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
