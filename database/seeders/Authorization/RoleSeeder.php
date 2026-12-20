<?php

namespace Database\Seeders\Authorization;

use App\Shared\Authorization\Services\RoleSynchronizer;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app(RoleSynchronizer::class)->sync();
    }
}
