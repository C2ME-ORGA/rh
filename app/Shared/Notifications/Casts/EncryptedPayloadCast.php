<?php

namespace App\Shared\Notifications\Casts;

use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<array<array-key, mixed>, array<array-key, mixed>>
 */
final class EncryptedPayloadCast implements CastsAttributes
{
    public bool $withoutObjectCaching = true;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! is_string($value) || $value === '') {
            throw NotificationCryptographicException::invalidEnvelope();
        }

        return app(NotificationPayloadCipher::class)->decrypt($value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if (! is_array($value)) {
            throw NotificationCryptographicException::encryptionFailed();
        }

        return app(NotificationPayloadCipher::class)->encrypt($value);
    }
}
