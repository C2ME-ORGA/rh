<?php

namespace App\Domains\Employees\Actions;

use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Events\EmployeeDeactivated;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\ActorResolver;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DeactivateEmployee
{
    public function __construct(
        private readonly ActorResolver $actors,
    ) {}

    public function execute(Employee $employee, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('deactivate', $employee);

        return DB::transaction(function () use ($employee, $actor): Employee {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedEmployee->status === EmployeeStatus::Inactive) {
                return $lockedEmployee;
            }

            $lockedEmployee->status = EmployeeStatus::Inactive;
            $lockedEmployee->save();

            EmployeeDeactivated::dispatch(
                (int) $lockedEmployee->getKey(),
                (int) $actor->getKey(),
                now()->toImmutable(),
            );

            return $lockedEmployee;
        });
    }
}
