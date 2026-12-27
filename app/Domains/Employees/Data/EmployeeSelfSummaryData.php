<?php

namespace App\Domains\Employees\Data;

use App\Domains\Employees\Enums\EmployeeStatus;
use Carbon\CarbonImmutable;

final readonly class EmployeeSelfSummaryData
{
    public function __construct(
        public string $employeeNumber,
        public EmployeeStatus $status,
        public ?string $establishmentName,
        public CarbonImmutable $companyEntryDate,
    ) {}
}
