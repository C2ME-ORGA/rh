<?php

namespace App\Shared\Audit\Support;

use Closure;

final class AuditContext
{
    private ?string $correlationId = null;

    public function current(): ?string
    {
        return $this->correlationId;
    }

    public function set(string $correlationId): void
    {
        AuditUuid::assertValid($correlationId, 'correlationId');

        $this->correlationId = $correlationId;
    }

    public function startNew(): string
    {
        $this->correlationId = AuditUuid::generate();

        return $this->correlationId;
    }

    public function resolve(): string
    {
        return $this->correlationId ?? $this->startNew();
    }

    public function clear(): void
    {
        $this->correlationId = null;
    }

    /**
     * Run a callback with a dedicated correlation identifier, restoring the
     * previous context afterwards. Intended for background jobs and commands
     * once their transport-level propagation is wired.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function runWith(string $correlationId, Closure $callback): mixed
    {
        AuditUuid::assertValid($correlationId, 'correlationId');

        $previous = $this->correlationId;
        $this->correlationId = $correlationId;

        try {
            return $callback();
        } finally {
            $this->correlationId = $previous;
        }
    }
}
