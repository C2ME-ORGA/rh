<?php

namespace Tests\Integration\Storage;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Tests\Integration\SqlIntegrationTestCase;

abstract class SqlStorageTestCase extends SqlIntegrationTestCase
{
    protected string $storageBasePath;

    protected string $storageRoot;

    protected string $publicStorageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshDatabase();

        $this->storageBasePath = storage_path('framework/testing/rh-storage-sql/'.Str::uuid());
        $this->storageRoot = $this->storageBasePath.DIRECTORY_SEPARATOR.'private';
        $this->publicStorageRoot = $this->storageBasePath.DIRECTORY_SEPARATOR.'public';

        config()->set([
            'filesystems.disks.local.driver' => 'local',
            'filesystems.disks.local.root' => $this->storageRoot,
            'filesystems.disks.local.throw' => false,
            'filesystems.disks.local.report' => false,
            'filesystems.disks.public.driver' => 'local',
            'filesystems.disks.public.root' => $this->publicStorageRoot,
            'filesystems.disks.public.throw' => false,
            'filesystems.disks.public.report' => false,
            'storage.documents.max_file_size_bytes' => 10 * 1024 * 1024,
        ]);

        $this->app->make('filesystem')->forgetDisk(['local', 'public']);
    }

    protected function tearDown(): void
    {
        try {
            $this->app->make('filesystem')->forgetDisk(['local', 'public']);
        } catch (\Throwable) {
            // L'application peut déjà être partiellement démontée.
        }

        if (is_dir($this->storageBasePath)) {
            (new Filesystem)->deleteDirectory($this->storageBasePath);
        }

        parent::tearDown();
    }
}
