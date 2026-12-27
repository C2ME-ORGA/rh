<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Data\AuditEventSummary;
use App\Shared\Audit\Models\AuditActivity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class AuditEventReader
{
    /**
     * @return array{items: list<AuditEventSummary>, total: int}
     */
    public function search(
        ?int $id = null,
        ?string $eventUuid = null,
        ?string $actorType = null,
        ?int $actorId = null,
        ?string $action = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $outcome = null,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $to = null,
        ?string $correlationId = null,
        int $limit = 25,
        int $offset = 0,
    ): array {
        $query = AuditActivity::query()
            ->where('log_name', SpatieAuditLogger::LOG_NAME);

        if ($id !== null) {
            $query->where('id', $id);
        }

        if ($eventUuid !== null) {
            $query->where('event_uuid', $eventUuid);
        }

        if ($actorType !== null) {
            $query->where('properties->actor_type', $actorType);
        }

        if ($actorId !== null) {
            $query->where('causer_id', $actorId);
        }

        if ($action !== null) {
            $query->where('description', $action);
        }

        if ($subjectType !== null) {
            $query->where('subject_type', $subjectType);
        }

        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }

        if ($outcome !== null) {
            $query->where('properties->outcome', $outcome);
        }

        if ($correlationId !== null) {
            $query->where('correlation_id', $correlationId);
        }

        if ($from !== null) {
            $query->where('created_at', '>=', $from->format('Y-m-d H:i:s'));
        }

        if ($to !== null) {
            $query->where('created_at', '<=', $to->format('Y-m-d H:i:s'));
        }

        $total = (clone $query)->count();

        $records = $query
            ->select([
                'id',
                'event_uuid',
                'description',
                'subject_type',
                'subject_id',
                'causer_id',
                'correlation_id',
                'properties',
                'created_at',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $items = [];

        foreach ($records as $record) {
            $properties = $record->properties;
            $properties = $properties instanceof Collection ? $properties : null;

            $actorType = $properties?->get('actor_type');
            $outcome = $properties?->get('outcome');
            $failureReason = $properties?->get('failure_reason');

            $occurredAt = $record->created_at?->toImmutable();

            $items[] = new AuditEventSummary(
                id: (int) $record->getKey(),
                eventUuid: (string) ($record->event_uuid ?? ''),
                action: (string) ($record->description ?? ''),
                actorType: is_string($actorType) ? $actorType : null,
                actorId: $this->positiveIntOrNull($record->causer_id),
                subjectType: is_string($record->subject_type) ? $record->subject_type : null,
                subjectId: $this->positiveIntOrNull($record->subject_id),
                outcome: is_string($outcome) ? $outcome : null,
                failureReason: is_string($failureReason) ? $failureReason : null,
                correlationId: (string) ($record->correlation_id ?? ''),
                occurredAt: $occurredAt,
            );
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    private function positiveIntOrNull(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $int === false ? null : $int;
    }
}
