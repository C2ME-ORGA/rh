<?php

namespace App\Domains\Employees\Actions;

use App\Domains\Employees\Events\EmployeeUpdated;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\ActorResolver;
use App\Domains\Employees\Services\EmployeeValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class UpdateEmployee
{
    public function __construct(
        private readonly ActorResolver $actors,
        private readonly EmployeeValidator $validator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Employee $employee, array $data, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('update', $employee);

        $validated = $this->validator->validateUpdate($data);

        return DB::transaction(function () use ($employee, $validated, $actor): Employee {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedEmployee->fill($validated);

            $changedFields = array_values(array_diff(
                array_keys($lockedEmployee->getDirty()),
                ['created_at', 'updated_at'],
            ));

            if ($changedFields === []) {
                return $lockedEmployee;
            }

            $lockedEmployee->save();

            EmployeeUpdated::dispatch(
                (int) $lockedEmployee->getKey(),
                (int) $actor->getKey(),
                now()->toImmutable(),
                $changedFields,
            );

            return $lockedEmployee;
        });
    }
}
