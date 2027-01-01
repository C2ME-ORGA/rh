<?php

namespace App\Shared\Notifications\Support;

enum NotificationAttemptStatus: string
{
    case Processing = 'processing';
    case Completed = 'completed';
}
