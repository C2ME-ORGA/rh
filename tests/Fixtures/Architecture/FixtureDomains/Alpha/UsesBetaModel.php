<?php

namespace Tests\Fixtures\Architecture\FixtureDomains\Alpha;

use Tests\Fixtures\Architecture\FixtureDomains\Beta\Models\BetaModel;

final class UsesBetaModel
{
    public function make(): BetaModel
    {
        return new BetaModel;
    }
}
