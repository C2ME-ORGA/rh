<?php

namespace App\Shared\Notifications\Support;

final readonly class NotificationFailureClassification
{
    public function __construct(
        public NotificationFailureCategory $category,
        public string $code,
        public string $message,
        public bool $retryable,
    ) {}
}
