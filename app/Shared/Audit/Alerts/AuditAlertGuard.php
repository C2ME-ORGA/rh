<?php

namespace App\Shared\Audit\Alerts;

use Closure;

/**
 * Empêche toute récursion de notification lorsqu'une alerte elle-même
 * rencontre une erreur de canal, de déduplication ou de destinataire.
 */
final class AuditAlertGuard
{
    private int $depth = 0;

    public function isActive(): bool
    {
        return $this->depth > 0;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T|false
     */
    public function run(Closure $callback): mixed
    {
        if ($this->depth > 0) {
            return false;
        }

        $this->depth++;

        try {
            return $callback();
        } finally {
            $this->depth--;
        }
    }
}
