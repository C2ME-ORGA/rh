<?php

namespace Tests\Fixtures\Architecture\SampleDomain\Contracts;

use Tests\Fixtures\Architecture\SampleDomain\Data\ValidatedHoursData;

interface ValidatedHoursQuery
{
    public function forEmployee(int $employeeId): ValidatedHoursData;
}
