<?php

namespace App\Domains\Employees\Models\Builders;

use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Policies\EmployeePolicy;
use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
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

    public function visibleTo(User $user): static
    {
        $authorization = app(AuthorizationService::class);

        if ($authorization->hasPermission($user, EmployeePolicy::ABILITY_VIEW)) {
            return $this;
        }

        if ($authorization->hasPermission($user, EmployeePolicy::ABILITY_SELF_VIEW)) {
            return $this->where('employees.user_id', $user->getKey());
        }

        return $this->whereRaw('0 = 1');
    }

    public function update(array $values): int
    {
        $this->assertProtectedColumnsAreNotUpdated(array_keys($values));

        return parent::update($values);
    }

    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        if ($values !== []) {
            $first = reset($values);
            $firstRow = is_array($first) ? $first : $values;
            $protectedInsertColumns = array_values(array_filter(
                array_keys($firstRow),
                fn (int|string $column): bool => $this->isProtectedUserAssociationColumn($column),
            ));
            $this->assertProtectedColumnsAreNotUpdated([
                ...$protectedInsertColumns,
                ...array_values(array_filter($update ?? [], 'is_string')),
            ]);
        }

        return parent::upsert($values, $uniqueBy, $update);
    }

    public function increment($column, $amount = 1, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateProtectedColumns(
            is_string($column) ? [$column] : [],
            $extra,
        );

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateProtectedColumns(
            is_string($column) ? [$column] : [],
            $extra,
        );

        return parent::decrement($column, $amount, $extra);
    }

    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateProtectedColumns(array_keys($columns), $extra);

        return parent::incrementEach($columns, $extra);
    }

    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->assertIncrementTargetsDoNotUpdateProtectedColumns(array_keys($columns), $extra);

        return parent::decrementEach($columns, $extra);
    }

    /**
     * @param  list<int|string>  $columns
     * @param  array<array-key, mixed>  $extra
     */
    private function assertIncrementTargetsDoNotUpdateProtectedColumns(array $columns, array $extra): void
    {
        $this->assertProtectedColumnsAreNotUpdated([...$columns, ...array_keys($extra)]);
    }

    /**
     * @param  list<int|string>  $columns
     */
    private function assertProtectedColumnsAreNotUpdated(array $columns): void
    {
        foreach ($columns as $column) {
            if ($this->isEmployeeNumberColumn($column)) {
                throw new LogicException('Le matricule d’un salarié est immuable après attribution.');
            }

            if ($this->isProtectedUserAssociationColumn($column)) {
                throw new LogicException(
                    'L’association utilisateur d’un salarié est gérée exclusivement par EmployeeAccountManager.',
                );
            }
        }
    }

    private function isEmployeeNumberColumn(int|string $column): bool
    {
        return in_array($column, ['employee_number', 'employees.employee_number'], true);
    }

    private function isProtectedUserAssociationColumn(int|string $column): bool
    {
        return in_array($column, ['user_id', 'employees.user_id'], true);
    }
}
