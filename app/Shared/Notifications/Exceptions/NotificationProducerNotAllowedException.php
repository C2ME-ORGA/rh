<?php

namespace App\Shared\Notifications\Exceptions;

use InvalidArgumentException;

final class NotificationProducerNotAllowedException extends InvalidArgumentException
{
    public static function forProducer(string $producer): self
    {
        return new self(sprintf('Le domaine producteur "%s" n\'est pas autorisé.', $producer));
    }
}
