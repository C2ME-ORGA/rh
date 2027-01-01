<?php

namespace App\Shared\Notifications\Support;

use RuntimeException;

final class NotificationReconciliationException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function invalidResolution(): self
    {
        return new self('La résolution de réconciliation est invalide.');
    }

    public static function distributionNotPending(): self
    {
        return new self('La distribution n’est pas en attente de réconciliation.');
    }

    public static function attemptNotReconcilable(): self
    {
        return new self('La tentative associée n’est pas réconciliable.');
    }

    public static function retryNotAllowed(): self
    {
        return new self('La politique de reprise ne permet pas de nouvelle tentative.');
    }

    public static function distributionChanged(): self
    {
        return new self('La distribution a changé pendant la réconciliation.');
    }
}
