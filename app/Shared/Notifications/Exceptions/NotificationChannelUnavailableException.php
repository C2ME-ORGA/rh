<?php

namespace App\Shared\Notifications\Exceptions;

use App\Shared\Notifications\Enums\NotificationChannel;
use RuntimeException;

final class NotificationChannelUnavailableException extends RuntimeException
{
    /**
     * @param  list<NotificationChannel>  $channels
     */
    public static function forChannels(array $channels): self
    {
        $labels = array_map(
            static fn (NotificationChannel $channel): string => $channel->value,
            $channels,
        );

        return new self(
            'Canal de notification indisponible : '.implode(', ', $labels).'.',
        );
    }
}
