<?php

namespace App\Shared\Notifications\Support;

enum NotificationAttemptResult: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Uncertain = 'uncertain';
}
