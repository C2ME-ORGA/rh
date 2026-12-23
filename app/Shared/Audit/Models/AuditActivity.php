<?php

namespace App\Shared\Audit\Models;

use App\Models\User;
use App\Shared\Audit\Models\Builders\AuditActivityBuilder;
use App\Shared\Audit\Models\Query\AuditQueryBuilder;
use App\Shared\Audit\Services\AuditWriteScope;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property-read User|null $causerUser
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

    /**
     * Relation de lecture dédiée à l'affichage Filament. Elle évite le
     * chargement morphTo qui échouerait sur un causer_type historique inconnu.
     *
     * @return BelongsTo<User, $this>
     */
    public function causerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'causer_id');
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('Un événement Audit ne peut pas être modifié après création.');
        }

        $isAuthorized = Closure::bind(
            static fn (AuditActivity $activity): bool => AuditWriteScope::isSaveAuthorized($activity),
            null,
            AuditWriteScope::class,
        );

        if (! $isAuthorized instanceof Closure || ! $isAuthorized($this)) {
            throw new LogicException(
                'Un événement Audit ne peut être créé que via App\\Shared\\Audit\\Contracts\\AuditLogger.',
            );
        }

        return parent::save($options);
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
