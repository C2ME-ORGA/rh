<?php

namespace App\Shared\Notifications\Support;

enum NotificationFailureCategory: string
{
    case Temporary = 'temporary';
    case Definitive = 'definitive';
    case Internal = 'internal';
    case Uncertain = 'uncertain';
}
