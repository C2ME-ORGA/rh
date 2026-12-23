<?php

namespace App\Shared\Audit\Models\Query;

use App\Shared\Audit\Models\Builders\AuditActivityBuilder;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Query builder de base du modèle AuditActivity : aucun chemin SQL direct
 * (y compris toBase()/getQuery()) ne peut modifier ou supprimer l'historique.
 * Seul l'insertion autorisée par AuditActivityBuilder::insertGetId() est
 * laissée passer.
 */
final class AuditQueryBuilder extends Builder
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function insert(array $values): never
    {
        $this->deny('insert');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function insertOrIgnore(array $values): never
    {
        $this->deny('insertOrIgnore');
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
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence
     */
    public function insertGetId(array $values, $sequence = null): int
    {
        if (! $this->isAuthorizedAuditInsertion()) {
            $this->deny('insertGetId');
        }

        return parent::insertGetId($values, $sequence);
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
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): never
    {
        $this->deny('updateOrInsert');
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        $this->deny('upsert');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): never
    {
        $this->deny('increment');
    }

    /**
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): never
    {
        $this->deny('incrementEach');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): never
    {
        $this->deny('decrement');
    }

    /**
     * @param  array<string, float|int>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): never
    {
        $this->deny('decrementEach');
    }

    /**
     * @param  int|string|null  $id
     */
    public function delete($id = null): never
    {
        $this->deny('delete');
    }

    public function truncate(): never
    {
        $this->deny('truncate');
    }

    private function isAuthorizedAuditInsertion(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12);

        foreach ($trace as $frame) {
            if (
                ($frame['class'] ?? null) === AuditActivityBuilder::class
                && $frame['function'] === 'insertGetId'
            ) {
                return true;
            }
        }

        return false;
    }

    private function deny(string $operation): never
    {
        throw new LogicException(
            "Un événement Audit est immuable : l'opération SQL {$operation} est interdite.",
        );
    }
}
