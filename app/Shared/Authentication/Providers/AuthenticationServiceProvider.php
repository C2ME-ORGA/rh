<?php

namespace App\Shared\Authentication\Providers;

use App\Shared\Authentication\Contracts\AccessStateReader;
use App\Shared\Authentication\Services\LaravelAccessStateReader;
use Illuminate\Support\ServiceProvider;

final class AuthenticationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AccessStateReader::class, LaravelAccessStateReader::class);
    }
}
