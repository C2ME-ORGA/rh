<?php

namespace App\Shared\Authentication\Providers;

use App\Shared\Authentication\Contracts\IdentityReader;
use App\Shared\Authentication\Services\LaravelIdentityReader;
use Illuminate\Support\ServiceProvider;

final class AuthenticationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IdentityReader::class, LaravelIdentityReader::class);
    }
}
