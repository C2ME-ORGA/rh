<?php

namespace App\Shared\Notifications\Enums;

enum NotificationRequestOutcome: string
{
    case Accepted = 'accepted';
    case Existing = 'existing';
}
