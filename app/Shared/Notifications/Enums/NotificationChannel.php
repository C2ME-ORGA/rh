<?php

namespace App\Shared\Notifications\Enums;

/**
 * Canaux publics de distribution, indépendants des noms techniques Laravel.
 */
enum NotificationChannel: string
{
    case Internal = 'internal';
    case Email = 'email';
}
