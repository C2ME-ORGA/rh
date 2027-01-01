<?php

namespace App\Shared\Storage\Providers;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Filesystem\PrivateDocumentDisk;
use App\Shared\Storage\Services\PrivateDocumentStorageService;
use App\Shared\Storage\Services\StorageDocumentStore;
use App\Shared\Storage\Support\DocumentIdentifierGenerator;
use App\Shared\Storage\Support\StorageConfiguration;
use App\Shared\Storage\Support\UuidDocumentIdentifierGenerator;
use Illuminate\Support\ServiceProvider;

final class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DocumentIdentifierGenerator::class, UuidDocumentIdentifierGenerator::class);
        $this->app->singleton(StorageConfiguration::class);
        $this->app->singleton(StorageDocumentStore::class);
        $this->app->singleton(PrivateDocumentDisk::class);
        $this->app->singleton(StorageService::class, PrivateDocumentStorageService::class);
    }
}
