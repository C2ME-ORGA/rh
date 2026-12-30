<?php

namespace App\Shared\Notifications\Models;

use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $distribution_id
 * @property int $attempt_number
 * @property NotificationAttemptStatus $status
 * @property NotificationAttemptResult|null $result
 * @property string|null $claim_token
 * @property Carbon $started_at
 * @property Carbon|null $execution_started_at
 * @property Carbon|null $completed_at
 * @property NotificationFailureCategory|null $failure_category
 * @property string|null $result_code
 * @property string|null $result_message
 * @property string|null $provider_reference
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read NotificationDistribution $distribution
 */
#[Fillable([
    'id',
    'distribution_id',
    'attempt_number',
    'status',
    'result',
    'claim_token',
    'started_at',
    'execution_started_at',
    'completed_at',
    'failure_category',
    'result_code',
    'result_message',
    'provider_reference',
])]
#[Hidden([
    'claim_token',
])]
final class NotificationAttempt extends Model
{
    protected $table = 'notification_attempts';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'status' => NotificationAttemptStatus::class,
            'result' => NotificationAttemptResult::class,
            'started_at' => 'datetime',
            'execution_started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failure_category' => NotificationFailureCategory::class,
        ];
    }

    /**
     * @return BelongsTo<NotificationDistribution, $this>
     */
    public function distribution(): BelongsTo
    {
        return $this->belongsTo(NotificationDistribution::class, 'distribution_id');
    }
}
