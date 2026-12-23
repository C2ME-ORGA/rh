<?php

namespace Database\Seeders\Authorization;

use App\Shared\Authorization\Services\PermissionSynchronizer;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $result = app(PermissionSynchronizer::class)->sync();

        if ($this->command === null) {
            return;
        }

        foreach ($result['undeclared'] as $permissionCode) {
            $this->command->warn(
                "Permission présente en base mais absente du registre : {$permissionCode}",
            );
        }
    }
}
