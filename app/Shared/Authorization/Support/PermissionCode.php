<?php

namespace App\Shared\Authorization\Support;

final class PermissionCode
{
    private const string PATTERN = '/^[a-z][a-z0-9-]*(?:\.[a-z][a-z0-9-]*)+$/';

    private const string SEGMENT_PATTERN = '/^[a-z][a-z0-9-]*$/';

    public static function isValid(string $code): bool
    {
        return preg_match(self::PATTERN, $code) === 1;
    }

    public static function isValidDomain(string $domain): bool
    {
        return preg_match(self::SEGMENT_PATTERN, $domain) === 1;
    }

    public static function belongsToDomain(string $code, string $domain): bool
    {
        return self::isValid($code)
            && self::isValidDomain($domain)
            && str_starts_with($code, $domain.'.');
    }
}
