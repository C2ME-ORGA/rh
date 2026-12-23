<?php

namespace App\Shared\Audit\Support;

use InvalidArgumentException;

final class AuditAction
{
    private const string PATTERN = '/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/';

    private const int MAX_LENGTH = 150;

    public static function isValid(string $action): bool
    {
        return $action !== ''
            && strlen($action) <= self::MAX_LENGTH
            && preg_match(self::PATTERN, $action) === 1;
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
