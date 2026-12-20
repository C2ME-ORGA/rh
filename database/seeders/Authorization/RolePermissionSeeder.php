<?php

namespace Database\Seeders\Authorization;

use App\Shared\Authorization\Services\RolePermissionSynchronizer;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(RolePermissionSynchronizer::class)->sync();
    }
}
