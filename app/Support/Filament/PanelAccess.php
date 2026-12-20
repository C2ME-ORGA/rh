<?php

namespace App\Support\Filament;

use App\Shared\Authorization\Enums\SystemRole;

final class PanelAccess
{
    public const string ADMIN = 'admin';

    public const string EMPLOYEE = 'employee';

    /**
     * @return list<string>
     */
    public static function allowedRoleCodes(string $panelId): array
    {
        return match ($panelId) {
            self::ADMIN => [
                SystemRole::TechnicalAdmin->value,
                SystemRole::Management->value,
            ],
            self::EMPLOYEE => [
                SystemRole::Employee->value,
            ],
            default => [],
        };
    }
}
