<?php

namespace App\Shared\Audit\Enums;

enum AuditAlertState: string
{
    case Degraded = 'degraded';
    case Restored = 'restored';
    case Unavailable = 'unavailable';

    public function label(): string
    {
        return match ($this) {
            self::Degraded => 'Dégradé',
            self::Restored => 'Rétabli',
            self::Unavailable => 'Indisponible',
        };
    }
}
