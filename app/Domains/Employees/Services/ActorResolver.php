<?php

namespace App\Domains\Employees\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

final class ActorResolver
{
    public function resolve(?User $actor = null): User
    {
        $actor ??= Auth::user();

        if (! $actor instanceof User) {
            throw new AuthorizationException('Authentification requise.');
        }

        return $actor;
    }
}
