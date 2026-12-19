<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\File;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $domainsPath = app_path('Domains');

        if (! File::isDirectory($domainsPath)) {
            return;
        }

        foreach (File::directories($domainsPath) as $domainPath) {
            $providersPath = $domainPath . DIRECTORY_SEPARATOR . 'Providers';

            if (! File::isDirectory($providersPath)) {
                continue;
            }

            foreach (File::files($providersPath) as $providerFile) {
                if ($providerFile->getExtension() !== 'php') {
                    continue;
                }

                $domain = basename($domainPath);
                $provider = $providerFile->getFilenameWithoutExtension();

                $providerClass = "App\\Domains\\{$domain}\\Providers\\{$provider}";

                if (class_exists($providerClass)) {
                    $this->app->register($providerClass);
                }
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
