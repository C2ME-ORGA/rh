<?php

namespace App\Shared\Notifications\Models;

use App\Shared\Notifications\Casts\EncryptedPayloadCast;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Notification native Laravel dont la colonne data est chiffrée au stockage
 * et déchiffrée de manière transparente à la lecture.
 */
final class EncryptedDatabaseNotification extends DatabaseNotification
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => EncryptedPayloadCast::class,
        ];
    }
}
