<?php

namespace App\Domains\Employees\Models\Builders;

use App\Domains\Employees\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * @extends Builder<Employee>
 */
final class EmployeeBuilder extends Builder
{
    public function delete(): never
    {
        throw new LogicException('Un salarié ne peut pas être supprimé physiquement ; utilisez la désactivation.');
    }

    public function forceDelete(): never
    {
        throw new LogicException('Un salarié ne peut pas être supprimé physiquement ; utilisez la désactivation.');
    }

    public function update(array $values): int
    {
        $this->assertEmployeeNumberIsNotUpdated(array_keys($values));

        return parent::update($values);
    }

    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        if ($values !== []) {
            $first = reset($values);
            $firstRow = is_array($first) ? $first : $values;
            $update ??= array_keys($firstRow);
            $this->assertEmployeeNumberIsNotUpdated(array_values(array_filter($update, 'is_string')));
        }

        return parent::upsert($values, $uniqueBy, $update);
    }

    public function increment($column, $amount = 1, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateEmployeeNumber(
            is_string($column) ? [$column] : [],
            $extra,
        );

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateEmployeeNumber(
            is_string($column) ? [$column] : [],
            $extra,
        );

        return parent::decrement($column, $amount, $extra);
    }

    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateEmployeeNumber(array_keys($columns), $extra);

        return parent::incrementEach($columns, $extra);
    }

    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateEmployeeNumber(array_keys($columns), $extra);

        return parent::decrementEach($columns, $extra);
    }

    /**
     * @param  list<int|string>  $columns
     * @param  array<array-key, mixed>  $extra
     */
    private function assertIncrementTargetsDoNotUpdateEmployeeNumber(array $columns, array $extra): void
    {
        $this->assertEmployeeNumberIsNotUpdated([...$columns, ...array_keys($extra)]);
    }

    /**
     * @param  list<int|string>  $columns
     */
    private function assertEmployeeNumberIsNotUpdated(array $columns): void
    {
        foreach ($columns as $column) {
            if (in_array($column, ['employee_number', 'employees.employee_number'], true)) {
                throw new LogicException('Le matricule d’un salarié est immuable après attribution.');
            }
        }
    }
}
