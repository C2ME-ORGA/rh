<?php

namespace App\Shared\Authorization\Contracts;

use App\Shared\Authorization\Data\PermissionDefinition;

interface PermissionRegistrar
{
    public function register(PermissionDefinition ...$definitions): void;
}
