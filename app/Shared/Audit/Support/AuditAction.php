<?php

namespace App\Shared\Audit\Support;

use InvalidArgumentException;

final class AuditAction
{
    private const string PATTERN = '/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/';

    public static function isValid(string $action): bool
    {
        return preg_match(self::PATTERN, $action) === 1;
    }

    public static function assertValid(string $action): void
    {
        if (! self::isValid($action)) {
            throw new InvalidArgumentException(
                "Identifiant d'action Audit invalide : {$action}. Format attendu : domaine.action.",
            );
        }
    }
}
