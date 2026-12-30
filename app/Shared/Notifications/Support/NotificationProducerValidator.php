<?php

namespace App\Shared\Notifications\Support;

use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Exceptions\NotificationProducerNotAllowedException;

final class NotificationProducerValidator
{
    /**
     * @throws NotificationProducerNotAllowedException
     */
    public function assertAllowed(NotificationProducerData $producer): void
    {
        if (! in_array($producer->code, $this->allowedProducers(), true)) {
            throw NotificationProducerNotAllowedException::forProducer($producer->code);
        }
    }

    /**
     * @return list<string>
     */
    public function allowedProducers(): array
    {
        $configured = config('notifications.producers', []);

        if (! is_array($configured)) {
            return [];
        }

        $allowed = [];

        foreach ($configured as $code) {
            if (
                is_string($code)
                && preg_match(NotificationProducerData::CODE_PATTERN, $code) === 1
            ) {
                $allowed[$code] = true;
            }
        }

        return array_keys($allowed);
    }
}
