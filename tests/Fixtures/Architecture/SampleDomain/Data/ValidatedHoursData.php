<?php

namespace Tests\Fixtures\Architecture\SampleDomain\Data;

final readonly class ValidatedHoursData
{
    public function __construct(
        public int $employeeId,
        public float $hours,
    ) {}
}
