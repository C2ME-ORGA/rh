<?php

namespace App\Shared\Audit\Models\Builders;

use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Services\SpatieAuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @extends Builder<AuditActivity>
 */
final class AuditActivityBuilder extends Builder
{
    /**
     * Empêche de remplacer le query builder restreint par un builder SQL non
     * protégé.
     *
     * @param  mixed  $query
     */
    public function setQuery($query): never
    {
        $this->deny('setQuery');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes = []): never
    {
        $this->deny('create');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createQuietly(array $attributes = []): never
    {
        $this->deny('createQuietly');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function forceCreate(array $attributes): never
    {
        $this->deny('forceCreate');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function forceCreateQuietly(array $attributes = []): never
    {
        $this->deny('forceCreateQuietly');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): never
    {
        $this->deny('update');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function updateFrom(array $values): never
    {
        $this->deny('updateFrom');
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        $this->deny('upsert');
    }

    /**
     * @param  array<int, string>|string|null  $column
     */
    public function touch($column = null): never
    {
        $this->deny('touch');
    }

    /**
     * @param  string|mixed  $column
     * @param  array<string, mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): never
    {
        $this->deny('increment');
    }

    /**
     * @param  string|mixed  $column
     * @param  array<string, mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): never
    {
        $this->deny('decrement');
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): never
    {
        $this->deny('incrementEach');
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): never
    {
        $this->deny('decrementEach');
    }

    public function delete(): never
    {
        $this->deny('delete');
    }

    public function forceDelete(): never
    {
        $this->deny('forceDelete');
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    public function insert(array $values): never
    {
        $this->deny('insert');
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence
     */
    public function insertGetId(array $values, $sequence = null): int
    {
        if (! $this->isAuthorizedInsertionStack()) {
            $this->deny('insertGetId');
        }

        return parent::insertGetId($values, $sequence);
    }

    /**
     * L'insertion Eloquent n'est autorisée que dans la pile d'appel exacte
     * d'une sauvegarde initiée par SpatieAuditLogger::record(). Aucun état
     * statique ni méthode publique d'autorisation n'est utilisé.
     */
    private function isAuthorizedInsertionStack(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 7);

        return $this->frameMatches($trace, 2, Model::class, 'insertAndSetId')
            && $this->frameMatches($trace, 3, Model::class, 'performInsert')
            && $this->frameMatches($trace, 4, Model::class, 'save')
            && $this->frameMatches($trace, 5, AuditActivity::class, 'save')
            && $this->frameMatches($trace, 6, SpatieAuditLogger::class, 'record');
    }

    /**
     * @param  list<array<string, mixed>>  $trace
     */
    private function frameMatches(array $trace, int $index, string $class, string $function): bool
    {
        $frame = $trace[$index] ?? null;

        if (! is_array($frame)) {
            return false;
        }

        return ($frame['class'] ?? null) === $class
            && ($frame['function'] ?? null) === $function;
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    public function insertOrIgnore(array $values): never
    {
        $this->deny('insertOrIgnore');
    }

    /**
     * @param  array<int, string>  $columns
     * @param  mixed  $query
     */
    public function insertUsing(array $columns, $query): never
    {
        $this->deny('insertUsing');
    }

    /**
     * @param  array<int, string>  $columns
     * @param  mixed  $query
     */
    public function insertOrIgnoreUsing(array $columns, $query): never
    {
        $this->deny('insertOrIgnoreUsing');
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<int, string>  $returning
     * @param  array<int, string>|string|null  $uniqueBy
     */
    public function insertOrIgnoreReturning(
        array $values,
        array $returning = ['*'],
        array|string|null $uniqueBy = null,
    ): never {
        $this->deny('insertOrIgnoreReturning');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): never
    {
        $this->deny('updateOrInsert');
    }

    public function truncate(): never
    {
        $this->deny('truncate');
    }

    private function deny(string $operation): never
    {
        throw new LogicException(
            "Un événement Audit est immuable : l'opération Eloquent {$operation} est interdite.",
        );
    }
}
