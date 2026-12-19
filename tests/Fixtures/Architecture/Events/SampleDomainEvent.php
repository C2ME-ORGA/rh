<?php

namespace Tests\Fixtures\Architecture\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final readonly class SampleDomainEvent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $label,
    ) {}
}
