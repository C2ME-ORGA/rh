<?php

namespace App\Shared\Audit\Services;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Support\AuditContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class SpatieAuditLogger implements AuditLogger
{
    public const string LOG_NAME = 'audit';

    public function __construct(
        private readonly AuditContext $context,
    ) {}

    public function record(AuditEventData $event): void
    {
        $correlationId = $event->correlationId ?? $this->context->resolve();

        $properties = [
            'actor_type' => $event->actorType->value,
            'outcome' => $event->outcome->value,
            'failure_reason' => $event->failureReason?->value,
            'ip_address' => $event->ipAddress,
            ...$event->properties,
        ];

        $activity = new AuditActivity;
        $activity->log_name = self::LOG_NAME;
        $activity->description = $event->action;
        $activity->event = null;
        $activity->subject_type = $event->subjectType;
        $activity->subject_id = $event->subjectId;
        $activity->causer_type = $event->actorType === AuditActorType::User
            ? (new User)->getMorphClass()
            : null;
        $activity->causer_id = $event->actorType === AuditActorType::User
            ? $event->actorId
            : null;
        $activity->event_uuid = $event->eventUuid;
        $activity->correlation_id = $correlationId;
        $activity->attribute_changes = null;
        $activity->properties = new Collection($properties);
        $activity->created_at = Carbon::instance($event->occurredAt);
        $activity->updated_at = Carbon::instance($event->occurredAt);
        $activity->save();
    }
}
