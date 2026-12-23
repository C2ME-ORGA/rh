<?php

namespace App\Shared\Audit\Services;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Support\AuditConfigurationGuard;
use App\Shared\Audit\Support\AuditConnectionGuard;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Audit\Support\AuditEventValidator;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;

final class SpatieAuditLogger implements AuditLogger
{
    public const string LOG_NAME = 'audit';

    private readonly AuditConfigurationGuard $configuration;

    private readonly AuditConnectionGuard $connections;

    public function __construct(
        private readonly AuditContext $context,
        ?AuditConfigurationGuard $configuration = null,
        ?AuditConnectionGuard $connections = null,
    ) {
        $this->configuration = $configuration ?? app(AuditConfigurationGuard::class);
        $this->connections = $connections ?? app(AuditConnectionGuard::class);
    }

    public function record(AuditEventData $event): void
    {
        AuditEventValidator::assertValid($event);
        $this->configuration->assertSafe();
        $this->connections->assertNoConflictingActiveTransactions();

        $correlationId = $event->correlationId ?? $this->context->resolve();
        AuditUuid::assertValid($correlationId, 'correlationId');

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

        self::runAuthorizedWrite($activity, fn () => $activity->save());
    }

    private static function runAuthorizedWrite(AuditActivity $activity, Closure $callback): mixed
    {
        $execute = Closure::bind(
            static function (AuditActivity $activity, Closure $callback): mixed {
                AuditWriteScope::begin($activity);

                try {
                    return $callback();
                } finally {
                    AuditWriteScope::end();
                }
            },
            null,
            AuditWriteScope::class,
        );

        return $execute($activity, $callback);
    }
}
