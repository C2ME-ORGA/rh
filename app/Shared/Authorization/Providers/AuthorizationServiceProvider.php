<?php

namespace App\Shared\Authorization\Providers;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Contracts\PermissionRegistrar;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Policies\PermissionPolicy;
use App\Shared\Authorization\Policies\RolePolicy;
use App\Shared\Authorization\Policies\UserPolicy;
use App\Shared\Authorization\Services\EloquentAuthorizationService;
use App\Shared\Authorization\Services\PermissionRegistry;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use App\Shared\Authorization\Support\PermissionCode;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class AuthorizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PermissionRegistry::class);
        $this->app->alias(PermissionRegistry::class, PermissionRegistrar::class);
        $this->app->singleton(AuthorizationService::class, EloquentAuthorizationService::class);
    }

    public function boot(PermissionRegistrar $permissions): void
    {
        $permissions->register(...AuthorizationPermissions::definitions());

        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Permission::class, PermissionPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        Gate::before(function (?User $user, string $ability): ?bool {
            if (! $user instanceof User || ! PermissionCode::isValid($ability)) {
                return null;
            }

            return $this->app->make(AuthorizationService::class)->hasPermission($user, $ability);
        });
    }
}
