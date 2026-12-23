<?php

namespace App\Shared\Audit\Enums;

enum AuditIncidentSeverity: string
{
    case Critical = 'critical';
    case Warning = 'warning';

    public function label(): string
    {
        return match ($this) {
            self::Critical => 'CRITICAL',
            self::Warning => 'WARNING',
        };
    }
}
