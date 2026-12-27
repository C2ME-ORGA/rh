<?php

namespace App\Shared\Audit\Database;

use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Query builder de base utilisé par toutes les connexions Laravel de
 * l'application. Il refuse toute écriture SQL construite via un query builder
 * (Eloquent ou DB::table) ciblant la table activity_log, y compris via
 * toBase()/getQuery(). La seule insertion autorisée passe par AuditActivity,
 * qui possède son propre builder restreint (AuditQueryBuilder).
 */
final class AuditGuardedQueryBuilder extends Builder
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function insert(array $values): bool
    {
        $this->assertWriteAllowed('insert');

        return parent::insert($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function insertOrIgnore(array $values): int
    {
        $this->assertWriteAllowed('insertOrIgnore');

        return parent::insertOrIgnore($values);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  non-empty-array<non-empty-string>  $returning
     * @param  non-empty-array<non-empty-string>|non-empty-string|null  $uniqueBy
     * @return Collection<int, mixed>
     */
    public function insertOrIgnoreReturning(
        array $values,
        array $returning = ['*'],
        array|string|null $uniqueBy = null,
    ): Collection {
        $this->assertWriteAllowed('insertOrIgnoreReturning');

        return parent::insertOrIgnoreReturning($values, $returning, $uniqueBy);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string|null  $sequence
     */
    public function insertGetId(array $values, $sequence = null): int
    {
        $this->assertWriteAllowed('insertGetId');

        return parent::insertGetId($values, $sequence);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  Closure|Builder|string  $query
     */
    public function insertUsing(array $columns, $query): int
    {
        $this->assertWriteAllowed('insertUsing');

        return parent::insertUsing($columns, $query);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  Closure|Builder|string  $query
     */
    public function insertOrIgnoreUsing(array $columns, $query): int
    {
        $this->assertWriteAllowed('insertOrIgnoreUsing');

        return parent::insertOrIgnoreUsing($columns, $query);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): int
    {
        $this->assertWriteAllowed('update');

        return parent::update($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function updateFrom(array $values): int
    {
        $this->assertWriteAllowed('updateFrom');

        return parent::updateFrom($values);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): bool
    {
        $this->assertWriteAllowed('updateOrInsert');

        return parent::updateOrInsert($attributes, $values);
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  non-empty-array<int, non-empty-string>|non-empty-string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        $this->assertWriteAllowed('upsert');

        return parent::upsert($values, $uniqueBy, $update);
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        $this->assertWriteAllowed('increment');

        return parent::increment($column, $amount, $extra);
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->assertWriteAllowed('incrementEach');

        return parent::incrementEach($columns, $extra);
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        $this->assertWriteAllowed('decrement');

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->assertWriteAllowed('decrementEach');

        return parent::decrementEach($columns, $extra);
    }

    /**
     * @param  int|string|null  $id
     */
    public function delete($id = null): int
    {
        $this->assertWriteAllowed('delete');

        return parent::delete($id);
    }

    public function truncate(): void
    {
        $this->assertWriteAllowed('truncate');

        parent::truncate();
    }

    private function assertWriteAllowed(string $operation): void
    {
        if (! $this->targetsAuditTable()) {
            return;
        }

        throw new LogicException(
            "Un événement Audit est immuable : l’opération SQL directe {$operation} sur activity_log est interdite. "
            .'Utilisez App\\Shared\\Audit\\Contracts\\AuditLogger.',
        );
    }

    private function targetsAuditTable(): bool
    {
        $from = $this->from;

        if ($from instanceof ExpressionContract) {
            $from = $from->getValue($this->grammar);
        }

        if (! is_string($from)) {
            return true;
        }

        $normalized = str_replace(['`', '"', '[', ']'], '', trim($from));
        $normalized = preg_replace('/\s+(?:as\s+)?[A-Za-z_][A-Za-z0-9_]*$/i', '', $normalized) ?? $normalized;
        $segments = explode('.', trim($normalized));
        $table = trim((string) end($segments));

        return strcasecmp($table, 'activity_log') === 0
            || str_contains(strtolower($normalized), 'activity_log');
    }
}
