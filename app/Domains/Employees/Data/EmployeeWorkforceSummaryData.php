<?php

namespace App\Domains\Employees\Data;

final readonly class EmployeeWorkforceSummaryData
{
    public function __construct(
        public int $totalCount,
        public int $activeCount,
        public int $inactiveCount,
    ) {}

    public function isEmpty(): bool
    {
        return $this->totalCount === 0;
    }
}
