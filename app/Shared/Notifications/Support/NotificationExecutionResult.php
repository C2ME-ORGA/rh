<?php

namespace App\Shared\Notifications\Support;

final readonly class NotificationExecutionResult
{
    public function __construct(
        public ?string $providerReference = null,
    ) {}
}
