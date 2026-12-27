<?php

namespace App\Shared\Audit\Enums;

enum AuditOutcome: string
{
    case Success = 'success';
    case Failure = 'failure';
}
