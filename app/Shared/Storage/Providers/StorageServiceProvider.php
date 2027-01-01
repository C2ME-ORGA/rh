<?php

namespace App\Shared\Storage\Providers;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Services\UnavailableStorageService;
use Illuminate\Support\ServiceProvider;

final class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StorageService::class, UnavailableStorageService::class);
    }
}
