<?php

namespace App\Shared\Notifications\Support;

final readonly class NotificationKey
{
    public function __construct(
        public string $id,
        #[\SensitiveParameter] private string $fingerprintKey,
        #[\SensitiveParameter] private string $idempotencyKeyHashKey,
    ) {}

    public function fingerprintHash(string $canonicalPayload): string
    {
        return hash_hmac('sha256', $canonicalPayload, $this->fingerprintKey);
    }

    public function idempotencyKeyHash(string $idempotencyKey): string
    {
        return hash_hmac('sha256', $idempotencyKey, $this->idempotencyKeyHashKey);
    }
}
