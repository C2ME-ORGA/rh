<?php

namespace App\Shared\Notifications\Enums;

enum NotificationDistributionStatus: string
{
    case Planned = 'planned';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case RetryPending = 'retry_pending';
    case DefinitiveFailed = 'definitive_failed';
    case Uncertain = 'uncertain';
}
