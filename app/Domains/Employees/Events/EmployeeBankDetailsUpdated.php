<?php

namespace App\Domains\Employees\Events;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final readonly class EmployeeBankDetailsUpdated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public int $employeeId,
        public int $actorId,
        public CarbonImmutable $occurredAt,
    ) {}
}
