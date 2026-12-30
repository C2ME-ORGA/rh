<?php

namespace App\Shared\Notifications\Support;

/**
 * Trace technique en mémoire d'un envoi, jamais sérialisée dans un job.
 */
final class NotificationTransportTrace
{
    private ?string $providerReference = null;

    public function recordProviderReference(mixed $reference): void
    {
        if (! is_string($reference) || $reference === '') {
            return;
        }

        if (strlen($reference) > 255) {
            return;
        }

        if (preg_match('/^[A-Za-z0-9._@<>+=\/-]+$/D', $reference) !== 1) {
            return;
        }

        $this->providerReference = $reference;
    }

    public function providerReference(): ?string
    {
        return $this->providerReference;
    }
}
