<?php

namespace App\Shared\Notifications\Models;

use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $distribution_id
 * @property string $attempt_id
 * @property Carbon $detected_at
 * @property string $detected_reason
 * @property string $before_status
 * @property string $after_status
 * @property NotificationReconciliationDecision $decision
 * @property string|null $justification
 * @property string|null $evidence_reference
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property Carbon|null $worker_quiescence_confirmed_at
 * @property string|null $worker_quiescence_reference
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read NotificationDistribution $distribution
 * @property-read NotificationAttempt $attempt
 */
#[Fillable([
    'id',
    'distribution_id',
    'attempt_id',
    'detected_at',
    'detected_reason',
    'before_status',
    'after_status',
    'decision',
    'justification',
    'evidence_reference',
    'actor_type',
    'actor_id',
    'worker_quiescence_confirmed_at',
    'worker_quiescence_reference',
    'resolved_at',
])]
final class NotificationReconciliation extends Model
{
    protected $table = 'notification_reconciliations';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decision' => NotificationReconciliationDecision::class,
            'detected_at' => 'datetime',
            'worker_quiescence_confirmed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<NotificationDistribution, $this>
     */
    public function distribution(): BelongsTo
    {
        return $this->belongsTo(NotificationDistribution::class, 'distribution_id');
    }

    /**
     * @return BelongsTo<NotificationAttempt, $this>
     */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(NotificationAttempt::class, 'attempt_id');
    }
}
