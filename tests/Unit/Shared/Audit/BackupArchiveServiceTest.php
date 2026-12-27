<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupArchiveService;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Backup\BackupManifestService;
use App\Shared\Audit\Backup\BackupPathPolicy;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class BackupArchiveServiceTest extends TestCase
{
    private string $directory;

    private BackupManifestService $manifests;

    private BackupArchiveService $archives;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-archive-'.Str::random(12);
        BackupFilesystem::ensurePrivateDirectory($this->directory);
        $this->manifests = new BackupManifestService;
        $this->archives = new BackupArchiveService($this->manifests);
    }

    protected function tearDown(): void
    {
        try {
            BackupFilesystem::deleteTree($this->directory);
        } catch (\Throwable) {
            // Nettoyage de test best-effort.
        }

        parent::tearDown();
    }

    private function buildSource(): array
    {
        $dump = '-- dump de test\nCREATE TABLE activity_log (id INT);\n';
        file_put_contents($this->directory.'/dump.sql', $dump);
        $file = $this->directory.'/note.txt';
        file_put_contents($file, 'note métier');
        $files = [[
            'relative' => 'employees/note.txt',
            'source' => $file,
            'size' => filesize($file),
            'sha256' => hash_file('sha256', $file),
        ]];
        $manifestBytes = $this->manifests->build(
            '123e4567-e89b-42d3-a456-426614174000',
            'testing',
            '2026-12-23T10:00:00Z',
            [
                'driver' => 'mysql',
                'server_version' => '8.4.0',
                'database' => 'rh_c2me_test',
                'dump_size' => strlen($dump),
                'dump_sha256' => hash('sha256', $dump),
            ],
            $files,
        );

        return [$manifestBytes, $this->directory.'/dump.sql', $files];
    }

    public function test_archive_round_trip_verifies_hashes_and_extracts_dump_and_files(): void
    {
        [$manifestBytes, $dumpPath, $files] = $this->buildSource();
        $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        $archive = $this->directory.'/archive.zip';
        $this->archives->create($archive, $manifestBytes, $dumpPath, $files);

        $verified = $this->archives->verify($archive, hash('sha256', $manifestBytes));
        $this->assertSame($manifest, $verified);

        $extractedDump = $this->directory.'/restored.sql';
        $this->archives->extractDump($archive, $extractedDump, (int) $manifest['database']['size'], (string) $manifest['database']['sha256']);
        $this->assertSame(file_get_contents($dumpPath), file_get_contents($extractedDump));

        $filesTarget = $this->directory.'/files-out';
        $this->archives->extractFiles($archive, $verified, $filesTarget);
        $this->assertSame('note métier', file_get_contents($filesTarget.'/employees/note.txt'));

        $this->assertThrowsBackup(fn () => $this->archives->extractFiles($archive, $verified, $filesTarget));
    }

    public function test_tampered_expected_hash_extra_entry_and_altered_entry_are_rejected(): void
    {
        [$manifestBytes, $dumpPath, $files] = $this->buildSource();
        $archive = $this->directory.'/archive.zip';
        $this->archives->create($archive, $manifestBytes, $dumpPath, $files);

        $this->assertThrowsBackup(fn () => $this->archives->verify($archive, str_repeat('0', 64)));

        $extra = $this->directory.'/extra.zip';
        copy($archive, $extra);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($extra));
        $zip->addFromString('intrus.txt', 'inattendu');
        $zip->close();
        $this->assertThrowsBackup(fn () => $this->archives->verify($extra));

        $altered = $this->directory.'/altered.zip';
        copy($archive, $altered);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($altered));
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if ($zip->getNameIndex($index) === 'files/employees/note.txt') {
                $zip->deleteIndex($index);
                break;
            }
        }
        $zip->addFromString('files/employees/note.txt', 'falsifié');
        $zip->close();
        $this->assertThrowsBackup(fn () => $this->archives->verify($altered));

        $this->assertThrowsBackup(fn () => $this->archives->extractDump($archive, $this->directory.'/bad.sql', 1, str_repeat('0', 64)));
    }

    public function test_manifest_and_path_policy_refuse_unsafe_or_incomplete_data(): void
    {
        $this->assertThrowsBackup(fn () => BackupPathPolicy::normalizeConfiguredRoot('storage'));
        $this->assertThrowsBackup(fn () => BackupPathPolicy::normalizeConfiguredRoot('../secret'));
        $this->assertThrowsBackup(fn () => BackupPathPolicy::normalizeConfiguredRoot('/etc/passwd'));
        $this->assertThrowsBackup(fn () => BackupPathPolicy::normalizeConfiguredRoot('.env'));

        $this->assertFalse(BackupPathPolicy::isSafeRelativeFile('.env'));
        $this->assertFalse(BackupPathPolicy::isSafeRelativeFile('employees/.env.local'));
        $this->assertFalse(BackupPathPolicy::isSafeRelativeFile('../employees/note.txt'));
        $this->assertFalse(BackupPathPolicy::isSafeRelativeFile('employees/logs/debug.txt'));
        $this->assertFalse(BackupPathPolicy::isSafeRelativeFile('storage'));
        $this->assertTrue(BackupPathPolicy::isSafeRelativeFile('employees/note.txt'));

        [$manifestBytes] = $this->buildSource();
        $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][0]['path'] = '../évasion.txt';
        $this->assertThrowsBackup(fn () => $this->manifests->validate($manifest));

        $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        $manifest['database']['includes_activity_log'] = false;
        $this->assertThrowsBackup(fn () => $this->manifests->validate($manifest));

        $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][] = $manifest['files'][0];
        $this->assertThrowsBackup(fn () => $this->manifests->validate($manifest));
    }

    private function assertThrowsBackup(callable $callback): void
    {
        try {
            $callback();
        } catch (BackupException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Une BackupException était attendue.');
    }
}
