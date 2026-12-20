<?php

namespace App\Domains\Employees\Policies;

use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Models\User;

final class EmployeeBankDetailsPolicy
{
    public function __construct(
        private readonly EmployeePolicy $employees,
    ) {}

    public function view(User $user, EmployeeBankDetails $bankDetails): bool
    {
        return $this->employees->viewBankDetails($user, $bankDetails->employee);
    }

    public function update(User $user, EmployeeBankDetails $bankDetails): bool
    {
        return $this->employees->updateBankDetails($user, $bankDetails->employee);
    }

    public function delete(User $user, EmployeeBankDetails $bankDetails): bool
    {
        return false;
    }
}
