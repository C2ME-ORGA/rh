<?php

namespace App\Shared\Notifications\Models;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $notification_request_id
 * @property NotificationChannel $channel
 * @property int $position
 * @property NotificationDistributionStatus $status
 * @property int $attempt_count
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read NotificationRequest $request
 * @property-read Collection<int, NotificationAttempt> $attempts
 */
#[Fillable([
    'id',
    'notification_request_id',
    'channel',
    'position',
    'status',
    'attempt_count',
    'last_attempt_at',
    'processed_at',
])]
final class NotificationDistribution extends Model
{
    protected $table = 'notification_distributions';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => NotificationChannel::class,
            'position' => 'integer',
            'status' => NotificationDistributionStatus::class,
            'attempt_count' => 'integer',
            'last_attempt_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<NotificationRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(NotificationRequest::class, 'notification_request_id');
    }

    /**
     * @return HasMany<NotificationAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(NotificationAttempt::class, 'distribution_id')
            ->orderBy('attempt_number');
    }
}
