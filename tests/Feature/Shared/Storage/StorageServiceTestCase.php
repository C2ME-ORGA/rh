<?php

namespace Tests\Feature\Shared\Storage;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use DateTimeInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionObject;
use ReflectionProperty;
use Tests\TestCase;

abstract class StorageServiceTestCase extends TestCase
{
    use RefreshDatabase;

    protected string $storageBasePath;

    protected string $storageRoot;

    protected string $publicStorageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storageBasePath = storage_path('framework/testing/rh-storage/'.Str::uuid());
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

    protected function storage(): StorageService
    {
        return $this->app->make(StorageService::class);
    }

    protected function upload(
        string $contents = 'contenu du document',
        string $fileName = 'contrat.pdf',
        string $mimeType = 'application/pdf',
    ): DocumentUploadData {
        return new DocumentUploadData($fileName, $mimeType, $contents);
    }

    protected function identifier(string $documentId): DocumentIdentifierData
    {
        return new DocumentIdentifierData($documentId);
    }

    protected function reference(string $documentId, ?int $versionNumber = null): DocumentReferenceData
    {
        return new DocumentReferenceData($documentId, $versionNumber);
    }

    protected function replaceRequest(
        string $documentId,
        string $contents,
        string $fileName = 'avenant.pdf',
        string $mimeType = 'application/pdf',
    ): ReplaceDocumentData {
        return new ReplaceDocumentData(
            $this->identifier($documentId),
            $this->upload($contents, $fileName, $mimeType),
        );
    }

    protected function storedStorageKey(string $documentId, ?int $versionNumber = null): string
    {
        $query = DB::table('storage_document_versions')->where('document_id', $documentId);

        if ($versionNumber !== null) {
            $query->where('version_number', $versionNumber);
        } else {
            $query->orderByDesc('version_number');
        }

        $key = $query->value('storage_key');

        $this->assertIsString($key);

        return $key;
    }

    protected function storedStorageKeys(string $documentId): array
    {
        $keys = DB::table('storage_document_versions')
            ->where('document_id', $documentId)
            ->orderBy('version_number')
            ->pluck('storage_key')
            ->all();

        $this->assertIsArray($keys);

        return array_values(array_map(static fn (mixed $key): string => (string) $key, $keys));
    }

    protected function privateDiskRootFileCount(): int
    {
        if (! is_dir($this->storageRoot)) {
            return 0;
        }

        return count((new Filesystem)->allFiles($this->storageRoot));
    }

    protected function assertPublicStorageIsEmpty(): void
    {
        if (! is_dir($this->publicStorageRoot)) {
            $this->assertDirectoryDoesNotExist($this->publicStorageRoot);

            return;
        }

        $this->assertSame([], (new Filesystem)->allFiles($this->publicStorageRoot));
    }

    /**
     * @param  list<string>  $forbiddenStrings
     */
    protected function assertNoInternalDetailsExposed(mixed $value, array $forbiddenStrings): void
    {
        $strings = [];
        $collect = function (mixed $current) use (&$collect, &$strings): void {
            if (is_string($current)) {
                $strings[] = $current;

                return;
            }

            if (is_array($current)) {
                foreach ($current as $item) {
                    $collect($item);
                }

                return;
            }

            if (! is_object($current) || $current instanceof DateTimeInterface) {
                return;
            }

            foreach ((new ReflectionObject($current))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->isInitialized($current)) {
                    $collect($property->getValue($current));
                }
            }
        };

        $collect($value);
        $serialized = implode("\n", $strings);

        foreach ($forbiddenStrings as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $serialized);
        }
    }
}
