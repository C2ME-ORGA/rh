<?php

namespace App\Domains\Employees\Actions;

use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Events\EmployeeCreated;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Services\ActorResolver;
use App\Domains\Employees\Services\EmployeeNumberGenerator;
use App\Domains\Employees\Services\EmployeeValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CreateEmployee
{
    public function __construct(
        private readonly ActorResolver $actors,
        private readonly EmployeeNumberGenerator $numbers,
        private readonly EmployeeValidator $validator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('create', Employee::class);

        $validated = $this->validator->validateCreate($data);

        return DB::transaction(function () use ($validated, $actor): Employee {
            $employeeNumber = $this->numbers->next();

            $employee = new Employee($validated);
            $employee->employee_number = $employeeNumber;
            $employee->status = EmployeeStatus::Active;
            $employee->save();

            EmployeeCreated::dispatch(
                (int) $employee->getKey(),
                (int) $actor->getKey(),
                now()->toImmutable(),
            );

            return $employee;
        });
    }
}
