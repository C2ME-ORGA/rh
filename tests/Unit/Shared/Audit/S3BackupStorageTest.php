<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\S3BackupStorage;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Str;
use Tests\TestCase;

class S3BackupStorageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-s3-'.Str::random(12);
        mkdir($this->directory, 0700, true);
        config()->set([
            'audit.backup.bucket' => 'c2me-rh-backups',
            'audit.backup.region' => 'gra',
            'audit.backup.endpoint' => 'https://s3.gra.io.cloud.ovh.net',
            'audit.backup.use_path_style_endpoint' => false,
            'audit.backup.access_key' => 'test-key',
            'audit.backup.secret_key' => 'test-secret',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);

        parent::tearDown();
    }

    private function client(MockHandler $handler): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => 'gra',
            'endpoint' => 'https://s3.gra.io.cloud.ovh.net',
            'use_path_style_endpoint' => false,
            'credentials' => [
                'key' => 'test-key',
                'secret' => 'test-secret',
            ],
            'handler' => $handler,
        ]);
    }

    public function test_versioning_must_be_enabled_and_errors_are_wrapped(): void
    {
        $handler = new MockHandler([
            new Result(['Status' => 'Enabled']),
            new Result(['Status' => 'Suspended']),
            new AwsException('refus réseau', new Command('GetBucketVersioning'), ['code' => 'AccessDenied']),
        ]);
        $client = $this->client($handler);
        $storage = new S3BackupStorage($client);

        $storage->assertVersioningEnabled();
        $request = $handler->getLastRequest();
        $this->assertNotNull($request);
        $this->assertStringContainsString('s3.gra.io.cloud.ovh.net', $request->getUri()->getHost());

        $this->assertThrowsBackup(fn () => $storage->assertVersioningEnabled(), 'Versioning');
        $this->assertThrowsBackup(fn () => $storage->assertVersioningEnabled(), 'Impossible de vérifier le versioning');
    }

    public function test_upload_sends_private_object_with_metadata_and_returns_version_id(): void
    {
        $handler = new MockHandler([new Result(['VersionId' => 'version-123'])]);
        $storage = new S3BackupStorage($this->client($handler));
        $source = $this->directory.'/source.c2me';
        file_put_contents($source, 'contenu chiffré');

        $version = $storage->upload('backups/production/2026/12/id/archive.c2me', $source, [
            'sha256' => hash('sha256', 'contenu chiffré'),
            'kind' => 'encrypted-backup',
        ]);

        $this->assertSame('version-123', $version);
        $request = $handler->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('', $request->getHeaderLine('x-amz-acl'));
        $this->assertSame(hash('sha256', 'contenu chiffré'), $request->getHeaderLine('x-amz-meta-sha256'));
        $this->assertSame('encrypted-backup', $request->getHeaderLine('x-amz-meta-kind'));
    }

    public function test_upload_failures_missing_version_and_bad_metadata_are_rejected(): void
    {
        $source = $this->directory.'/source.c2me';
        file_put_contents($source, 'contenu');

        $withoutVersion = new S3BackupStorage($this->client(new MockHandler([new Result([])])));
        $this->assertThrowsBackup(fn () => $withoutVersion->upload('objets/test', $source), 'VersionId');

        $networkFailure = new S3BackupStorage($this->client(new MockHandler([
            new AwsException('indisponible', new Command('PutObject'), ['code' => 'ServiceUnavailable']),
        ])));
        $this->assertThrowsBackup(fn () => $networkFailure->upload('objets/test', $source), 'Téléversement S3');

        $storage = new S3BackupStorage($this->client(new MockHandler));
        $this->assertThrowsBackup(fn () => $storage->upload('objets/test', $source, ['bad' => "ligne\nnouvelle"]));
        $this->assertThrowsBackup(fn () => $storage->upload('../évasion', $source));
        $this->assertThrowsBackup(fn () => $storage->upload('objets/test', $this->directory.'/absent'));
    }

    public function test_multipart_upload_returns_version_id(): void
    {
        $source = $this->directory.'/large.c2me';
        $handle = fopen($source, 'wb');

        if ($handle === false) {
            $this->fail('Création du fichier de test impossible.');
        }

        fseek($handle, 16_777_216);
        fwrite($handle, 'x');
        fclose($handle);

        $handler = new MockHandler([
            new Result(['UploadId' => 'upload-1', 'Bucket' => 'c2me-rh-backups', 'Key' => 'objets/large']),
            new Result(['ETag' => '"etag-1"']),
            new Result(['ETag' => '"etag-2"']),
            new Result(['VersionId' => 'version-multipart']),
        ]);
        $storage = new S3BackupStorage($this->client($handler));

        $version = $storage->upload('objets/large', $source, ['sha256' => str_repeat('a', 64)]);

        $this->assertSame('version-multipart', $version);
    }

    public function test_get_download_stream_hash_head_and_not_found(): void
    {
        $client = $this->client(new MockHandler([
            new Result(['Body' => Utils::streamFor('document-signé'), 'ContentLength' => 14]),
            new Result(['Body' => Utils::streamFor('contenu-objet'), 'ContentLength' => 13]),
            new AwsException('absent', new Command('GetObject'), ['code' => 'NoSuchKey']),
            new Result(['ContentLength' => 14, 'VersionId' => 'v1', 'Metadata' => ['sha256' => strtoupper(str_repeat('A', 64))]]),
            new Result(['Body' => Utils::streamFor('trop-long-contenu')]),
            new Result(['Body' => Utils::streamFor('trop-long-contenu')]),
        ]));
        $storage = new S3BackupStorage($client);

        $this->assertSame('document-signé', $storage->get('indexes/production/backups.json', 'v1'));

        $destination = $this->directory.'/download.c2me';
        $storage->download('backups/production/2026/12/id/archive.c2me', $destination, 'v1');
        $this->assertSame('contenu-objet', file_get_contents($destination));

        $this->assertNull($storage->get('indexes/production/backups.json', 'v1'));

        $head = $storage->head('backups/production/2026/12/id/archive.c2me', 'v1');
        $this->assertSame(14, $head['size']);
        $this->assertSame('v1', $head['version_id']);
        $this->assertSame(str_repeat('a', 64), $head['sha256_metadata']);

        $this->assertThrowsBackup(fn () => $storage->get('indexes/production/backups.json', null, 4));

        $hash = $storage->streamHash('backups/production/2026/12/id/archive.c2me', 'v1');
        $this->assertSame(strlen('trop-long-contenu'), $hash['size']);
        $this->assertSame(hash('sha256', 'trop-long-contenu'), $hash['sha256']);
    }

    public function test_configuration_validation_rejects_incomplete_or_insecure_settings(): void
    {
        config()->set('audit.backup.access_key', null);
        $storage = new S3BackupStorage;
        $this->assertThrowsBackup(fn () => $storage->assertVersioningEnabled(), 'Configuration S3');

        config()->set('audit.backup.access_key', 'test-key');
        config()->set('audit.backup.endpoint', 'http://s3.gra.io.cloud.ovh.net');
        $this->assertThrowsBackup(fn () => $storage->assertVersioningEnabled(), 'HTTPS');

        config()->set('audit.backup.endpoint', 'https://s3.gra.io.cloud.ovh.net');
        config()->set('audit.backup.bucket', '');
        $this->assertThrowsBackup(fn () => $storage->assertVersioningEnabled(), 'Bucket');
    }

    private function assertThrowsBackup(callable $callback, ?string $contains = null): void
    {
        try {
            $callback();
        } catch (BackupException $exception) {
            $this->addToAssertionCount(1);

            if ($contains !== null) {
                $this->assertStringContainsString($contains, $exception->getMessage());
            }

            return;
        }

        $this->fail('Une BackupException était attendue.');
    }
}
