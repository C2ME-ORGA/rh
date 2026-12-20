<?php

namespace App\Domains\Employees\Actions;

use App\Domains\Employees\Events\EmployeeBankDetailsUpdated;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Services\ActorResolver;
use App\Domains\Employees\Services\EmployeeValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class UpdateEmployeeBankDetails
{
    public function __construct(
        private readonly ActorResolver $actors,
        private readonly EmployeeValidator $validator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Employee $employee, array $data, ?User $actor = null): EmployeeBankDetails
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('updateBankDetails', $employee);

        $validated = $this->validator->validateBankDetails($data);

        return DB::transaction(function () use ($employee, $validated, $actor): EmployeeBankDetails {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $bankDetails = EmployeeBankDetails::query()
                ->where('employee_id', $lockedEmployee->getKey())
                ->lockForUpdate()
                ->first();

            if ($bankDetails === null) {
                $bankDetails = new EmployeeBankDetails($validated);
                $bankDetails->employee_id = $lockedEmployee->getKey();
            } else {
                $bankDetails->fill($validated);
            }

            $bankDetails->save();

            EmployeeBankDetailsUpdated::dispatch(
                (int) $lockedEmployee->getKey(),
                (int) $actor->getKey(),
                now()->toImmutable(),
            );

            return $bankDetails;
        });
    }
}
