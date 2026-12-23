<?php

namespace App\Shared\Audit\Models;

use App\Shared\Audit\Models\Builders\AuditActivityBuilder;
use App\Shared\Audit\Models\Query\AuditQueryBuilder;
use App\Shared\Audit\Services\SpatieAuditLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\Activitylog\Models\Activity;

/**
 * Native Spatie Activity model, extended only to expose the Audit specific
 * columns, their casts and the immutability constraints.
 *
 * @property int $id
 * @property string|null $log_name
 * @property string $description
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $event
 * @property string|null $causer_type
 * @property int|null $causer_id
 * @property Collection<string, mixed>|null $attribute_changes
 * @property Collection<string, mixed>|null $properties
 * @property string $event_uuid
 * @property string $correlation_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseEloquentBuilder(AuditActivityBuilder::class)]
final class AuditActivity extends Activity
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'event_uuid' => 'string',
            'correlation_id' => 'string',
        ];
    }

    /**
     * Le query builder de base refuse toute écriture SQL directe, y compris
     * via getQuery()/toBase(). Seule l'insertion initiée par le logger Audit
     * est autorisée.
     */
    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        return new AuditQueryBuilder(
            $connection,
            $connection->getQueryGrammar(),
            $connection->getPostProcessor(),
        );
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('Un événement Audit ne peut pas être modifié après création.');
        }

        if (! self::isDirectSpatieLoggerRecordCall()) {
            throw new LogicException(
                'Un événement Audit ne peut être créé que via App\\Shared\\Audit\\Contracts\\AuditLogger.',
            );
        }

        return parent::save($options);
    }

    /**
     * L'autorisation d'insertion n'existe que pendant l'appel direct de
     * SpatieAuditLogger::record() au modèle. Aucun état statique, aucune
     * fenêtre publique ne peut être ouvert par du code applicatif.
     */
    private static function isDirectSpatieLoggerRecordCall(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);

        return self::frameMatches($trace, 1, self::class, 'save')
            && self::frameMatches($trace, 2, SpatieAuditLogger::class, 'record');
    }

    /**
     * @param  list<array<string, mixed>>  $trace
     */
    private static function frameMatches(array $trace, int $index, string $class, string $function): bool
    {
        $frame = $trace[$index] ?? null;

        if (! is_array($frame)) {
            return false;
        }

        return ($frame['class'] ?? null) === $class
            && ($frame['function'] ?? null) === $function;
    }

    public function delete(): never
    {
        throw new LogicException('Un événement Audit ne peut pas être supprimé.');
    }

    public function forceDelete(): never
    {
        throw new LogicException('Un événement Audit ne peut pas être supprimé.');
    }

    /**
     * @param  Collection<int|string, mixed>|array<int|string, mixed>|int|string  $ids
     */
    public static function destroy($ids): never
    {
        throw new LogicException('Les événements Audit ne peuvent pas être supprimés.');
    }

    /**
     * @param  Collection<int|string, mixed>|array<int|string, mixed>|int|string  $ids
     */
    public static function forceDestroy($ids): never
    {
        throw new LogicException('Les événements Audit ne peuvent pas être supprimés.');
    }
}
