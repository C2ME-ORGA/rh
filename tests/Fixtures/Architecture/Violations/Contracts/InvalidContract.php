<?php

namespace Tests\Fixtures\Architecture\Violations\Contracts;

use Illuminate\Database\Eloquent\Model;

interface InvalidContract
{
    public function model(): Model;
}
