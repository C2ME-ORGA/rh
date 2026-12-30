<?php

namespace App\Shared\Notifications\Data;

use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;

final readonly class NotificationProducerData
{
    public const int MAX_LENGTH = 64;

    public const string CODE_PATTERN = '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D';

    public function __construct(
        public string $code,
    ) {
        if (strlen($code) > self::MAX_LENGTH || preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new InvalidNotificationRequestException(
                'Le code du domaine producteur doit respecter la convention technique définie.',
            );
        }
    }
}
