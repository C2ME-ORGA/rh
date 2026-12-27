<?php

namespace App\Domains\Employees\Data;

final readonly class EmployeeEstablishmentCountData
{
    public function __construct(
        public ?string $establishmentName,
        public int $employeeCount,
    ) {}
}
