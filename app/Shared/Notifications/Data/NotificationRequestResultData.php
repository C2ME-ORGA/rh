<?php

namespace App\Shared\Notifications\Data;

use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use InvalidArgumentException;

final readonly class NotificationRequestResultData
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /**
     * @var list<NotificationDistributionData>
     */
    public array $distributions;

    /**
     * @param  array<array-key, mixed>  $distributions
     */
    public function __construct(
        public string $requestId,
        public NotificationRequestOutcome $outcome,
        array $distributions,
    ) {
        if (preg_match(self::UUID_PATTERN, $requestId) !== 1) {
            throw new InvalidArgumentException('L\'identifiant de demande doit être un UUID valide.');
        }

        if ($distributions === [] || ! array_is_list($distributions)) {
            throw new InvalidArgumentException('Le résultat doit contenir au moins une distribution.');
        }

        $validatedDistributions = [];
        $seenChannels = [];

        foreach ($distributions as $distribution) {
            if (! $distribution instanceof NotificationDistributionData) {
                throw new InvalidArgumentException(
                    'Chaque distribution du résultat doit être une NotificationDistributionData valide.',
                );
            }

            if (isset($seenChannels[$distribution->channel->value])) {
                throw new InvalidArgumentException(
                    'Un canal ne peut pas apparaître plusieurs fois dans le résultat.',
                );
            }

            $seenChannels[$distribution->channel->value] = true;
            $validatedDistributions[] = $distribution;
        }

        $this->distributions = $validatedDistributions;
    }
}
