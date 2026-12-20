<?php

namespace App\Shared\Authorization\Contracts;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

interface AuthorizationService
{
    public function hasPermission(User $user, string $permission): bool;

    /**
     * @throws AuthorizationException
     */
    public function authorize(User $user, string $permission): void;

    public function hasRole(User $user, string $roleCode): bool;
}
