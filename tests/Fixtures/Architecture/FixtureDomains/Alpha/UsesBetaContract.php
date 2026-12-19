<?php

namespace Tests\Fixtures\Architecture\FixtureDomains\Alpha;

use Tests\Fixtures\Architecture\FixtureDomains\Beta\Contracts\BetaQuery;

final class UsesBetaContract
{
    public function __construct(
        public readonly BetaQuery $query,
    ) {}
}
