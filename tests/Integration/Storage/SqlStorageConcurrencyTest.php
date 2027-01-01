<?php

namespace Tests\Integration\Storage;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Enums\IntegrityStatus;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Integration\Notifications\Concurrency\ConcurrencyTestCase;

class SqlStorageConcurrencyTest extends ConcurrencyTestCase
{
    private string $storageBasePath = '';

    private string $storageRoot = '';

    private string $publicStorageRoot = '';

    protected function setUp(): void
    {
        parent::setUp();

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

        $basePath = $this->storageBasePath;

        try {
            parent::tearDown();
        } finally {
            if ($basePath !== '' && is_dir($basePath)) {
                (new Filesystem)->deleteDirectory($basePath);
            }
        }
    }

    public function test_concurrent_replacements_produce_unique_contiguous_versions_without_orphan_files(): void
    {
        $service = $this->app->make(StorageService::class);
        $initial = $service->store(new DocumentUploadData(
            'initial.pdf',
            'application/pdf',
            'contenu initial',
        ));
        $documentId = $initial->documentId;

        $orchestrator = $this->newScenario('C-01');
        $workers = [];

        foreach ([
            ['id' => 'storage-worker-a', 'contents' => 'contenu concurrent A'],
            ['id' => 'storage-worker-b', 'contents' => 'contenu concurrent B'],
        ] as $worker) {
            $workers[] = [
                'worker_id' => $worker['id'],
                'operation' => 'storage_replace',
                'parameters' => [
                    'document_id' => $documentId,
                    'contents' => $worker['contents'],
                    'file_name' => $worker['id'].'.txt',
                    'mime_type' => 'text/plain',
                    'storage_root' => $this->storageRoot,
                ],
            ];
        }

        try {
            $this->startSynchronized($orchestrator, $workers, 'start-storage-replace');
            $workerIds = array_column($workers, 'worker_id');
            $results = $orchestrator->collect($workerIds);
            $this->assertIndependentConnections($results, 2);
            $this->assertWorkersExitedSuccessfully($results);

            $versionRows = DB::table('storage_document_versions')
                ->where('document_id', $documentId)
                ->orderBy('version_number')
                ->get();

            $versionNumbers = $versionRows
                ->pluck('version_number')
                ->map(static fn (mixed $value): int => (int) $value)
                ->all();
            $this->assertSame([1, 2, 3], $versionNumbers);

            $workerVersionNumbers = [];

            foreach ($results as $result) {
                $workerVersionNumbers[] = (int) ($result->data['version_number'] ?? 0);
            }

            sort($workerVersionNumbers);
            $this->assertSame([2, 3], $workerVersionNumbers);

            $metadata = $service->metadata(new DocumentIdentifierData($documentId));
            $this->assertSame(3, $metadata->versionCount);
            $this->assertSame(3, $metadata->currentVersion->versionNumber);

            $versions = $service->versions(new DocumentIdentifierData($documentId));
            $this->assertSame(
                [1, 2, 3],
                array_map(static fn ($version): int => $version->versionNumber, $versions->versions),
            );

            $files = (new Filesystem)->allFiles($this->storageRoot);
            $this->assertCount(3, $files);
            $this->assertSame([], is_dir($this->publicStorageRoot) ? (new Filesystem)->allFiles($this->publicStorageRoot) : []);

            $contents = [];

            foreach ([1, 2, 3] as $versionNumber) {
                $integrity = $service->verifyIntegrity(new DocumentReferenceData($documentId, $versionNumber));
                $this->assertSame(IntegrityStatus::Valid, $integrity->status);
                $contents[$versionNumber] = $service->read(
                    new DocumentReferenceData($documentId, $versionNumber),
                )->contents;
            }

            $this->assertSame('contenu initial', $contents[1]);
            $concurrentContents = [$contents[2], $contents[3]];
            sort($concurrentContents);
            $expectedContents = ['contenu concurrent A', 'contenu concurrent B'];
            sort($expectedContents);
            $this->assertSame($expectedContents, $concurrentContents);

            $this->reportScenario(
                $orchestrator,
                1,
                [
                    'versions' => count($versionNumbers),
                    'files' => count($files),
                    'worker_versions' => implode(',', $workerVersionNumbers),
                ],
                [
                    'versions_are_unique_and_contiguous' => $versionNumbers === [1, 2, 3],
                    'both_workers_produced_distinct_next_versions' => $workerVersionNumbers === [2, 3],
                    'no_orphan_file_remains' => count($files) === 3,
                ],
            );
        } finally {
            $this->finishScenario($orchestrator);
        }
    }
}
