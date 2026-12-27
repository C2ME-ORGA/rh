<?php

namespace App\Shared\Audit\Enums;

enum AuditActorType: string
{
    case User = 'user';
    case System = 'system';
    case Anonymous = 'anonymous';
}
