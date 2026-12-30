<?php

namespace App\Shared\Notifications\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $producer
 * @property string $idempotency_key_hash
 * @property string $fingerprint
 * @property string $key_id
 * @property string $notification_type
 * @property string $recipient_payload
 * @property string $content_payload
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, NotificationDistribution> $distributions
 */
#[Fillable([
    'id',
    'producer',
    'idempotency_key_hash',
    'fingerprint',
    'key_id',
    'notification_type',
    'recipient_payload',
    'content_payload',
])]
#[Hidden([
    'idempotency_key_hash',
    'fingerprint',
    'key_id',
    'recipient_payload',
    'content_payload',
])]
final class NotificationRequest extends Model
{
    protected $table = 'notification_requests';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return HasMany<NotificationDistribution, $this>
     */
    public function distributions(): HasMany
    {
        return $this->hasMany(NotificationDistribution::class, 'notification_request_id')
            ->orderBy('position');
    }
}
