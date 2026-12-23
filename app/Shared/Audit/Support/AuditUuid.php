<?php

namespace App\Shared\Audit\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

final class AuditUuid
{
    public static function isValid(string $value): bool
    {
        return Str::isUuid($value);
    }

    public static function generate(): string
    {
        return (string) Str::uuid();
    }

    public static function assertValid(string $value, string $field): void
    {
        if (! self::isValid($value)) {
            throw new InvalidArgumentException("Le champ {$field} doit être un UUID valide.");
        }
    }
}
