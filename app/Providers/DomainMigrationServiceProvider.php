<?php

namespace App\Providers;

use App\Support\Migrations\DomainMigrationDiscovery;
use Illuminate\Support\ServiceProvider;

class DomainMigrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $paths = app(DomainMigrationDiscovery::class)->paths($this->domainsPath());

        if ($paths !== []) {
            $this->loadMigrationsFrom($paths);
        }
    }

    public function boot(): void
    {
        //
    }

    protected function domainsPath(): string
    {
        return app_path('Domains');
    }
}
