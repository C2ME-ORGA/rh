<?php

namespace App\Domains\Employees\Providers;

use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Policies\EmployeeBankDetailsPolicy;
use App\Domains\Employees\Policies\EmployeePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class EmployeesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(EmployeeBankDetails::class, EmployeeBankDetailsPolicy::class);
    }
}
