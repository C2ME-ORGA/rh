<?php

namespace App\Domains\Employees\Services;

use App\Domains\Employees\Data\EmployeeSelfSummaryData;
use App\Domains\Employees\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class EmployeeSelfProfileReader
{
    public function findForUser(User $user): ?Employee
    {
        return $this->employeeForUser($user);
    }

    public function summaryForUser(User $user): ?EmployeeSelfSummaryData
    {
        $employee = $this->employeeForUser($user, [
            'id',
            'employee_number',
            'status',
            'establishment_name',
            'company_entry_date',
        ]);

        if (! $employee instanceof Employee) {
            return null;
        }

        return new EmployeeSelfSummaryData(
            employeeNumber: $employee->employee_number,
            status: $employee->status,
            establishmentName: $employee->establishment_name,
            companyEntryDate: $employee->company_entry_date,
        );
    }

    /**
     * @param  list<string>|null  $columns
     */
    private function employeeForUser(User $user, ?array $columns = null): ?Employee
    {
        Gate::forUser($user)->authorize('viewOwnProfile', Employee::class);

        $query = Employee::query()
            ->visibleTo($user)
            ->where('employees.user_id', $user->getKey());

        return $columns === null
            ? $query->first()
            : $query->first($columns);
    }
}
