<?php

namespace Tests\Fixtures\Architecture\SharedFixture;

use App\Domains\Employees\Models\Employee;

final class ViolatingShared
{
    public function modelClass(): string
    {
        return Employee::class;
    }
}
