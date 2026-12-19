<?php

namespace Tests\Fixtures\Architecture\SampleDomain\Queries;

use Tests\Fixtures\Architecture\SampleDomain\Contracts\ValidatedHoursQuery;
use Tests\Fixtures\Architecture\SampleDomain\Data\ValidatedHoursData;

final class EloquentValidatedHoursQuery implements ValidatedHoursQuery
{
    public function forEmployee(int $employeeId): ValidatedHoursData
    {
        return new ValidatedHoursData($employeeId, 7.5);
    }
}
