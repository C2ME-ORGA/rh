<?php

namespace App\Shared\Audit\Enums;

enum AuditPostDeployStatus: string
{
    case Passed = 'passed';
    case Warning = 'warning';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
