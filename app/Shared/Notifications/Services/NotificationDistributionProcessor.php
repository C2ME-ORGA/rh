<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Support\NotificationDistributionClaim;
use RuntimeException;
use Throwable;

/**
 * Orchestre la revendication, l'exécution du canal et la finalisation.
 */
final class NotificationDistributionProcessor
{
    public function __construct(
        private readonly NotificationDistributionClaimer $claimer,
        private readonly NotificationPayloadLoader $payloadLoader,
        private readonly NotificationChannelExecutor $channelExecutor,
        private readonly NotificationDistributionFinalizer $finalizer,
    ) {}

    public function process(string $distributionId): void
    {
        $claim = $this->claimer->claim($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            return;
        }

        $payload = $this->payloadLoader->load($claim);

        try {
            $this->channelExecutor->execute($claim, $payload);
        } catch (Throwable) {
            $this->finalizer->markFailed($claim);

            throw new RuntimeException('L’exécution de la distribution de notification a échoué.');
        }

        $this->finalizer->markSucceeded($claim);
    }
}
