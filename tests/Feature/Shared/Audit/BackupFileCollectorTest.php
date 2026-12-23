<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFileCollector;
use App\Shared\Audit\Backup\BackupFilesystem;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupFileCollectorTest extends TestCase
{
    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $path) {
            try {
                BackupFilesystem::deleteTree($path);
            } catch (\Throwable) {
                // Nettoyage best-effort des répertoires de test.
            }
        }

        parent::tearDown();
    }

    public function test_collects_only_explicit_whitelist_files_in_stable_order(): void
    {
        $collector = new BackupFileCollector;
        $root = 'tests/Fixtures/Audit/Backup/business';
        $collector->preflight([$root], sys_get_temp_dir());

        $files = $collector->collect([$root], sys_get_temp_dir());

        $this->assertCount(2, $files);
        $this->assertSame(
            [
                'tests/Fixtures/Audit/Backup/business/employees/note.txt',
                'tests/Fixtures/Audit/Backup/business/employees/second.txt',
            ],
            array_column($files, 'relative'),
        );
        $this->assertGreaterThan(0, $files[0]['size']);
        $this->assertSame(hash_file('sha256', base_path($files[0]['relative'])), $files[0]['sha256']);
    }

    public function test_denied_sensitive_and_excluded_files_are_never_collected_and_working_dir_is_skipped(): void
    {
        $relativeRoot = 'storage/app/private/audit-collector-'.Str::random(8);
        $root = base_path($relativeRoot);
        $this->cleanup[] = $root;
        BackupFilesystem::ensurePrivateDirectory($root);
        BackupFilesystem::ensurePrivateDirectory($root.'/work');
        BackupFilesystem::ensurePrivateDirectory($root.'/employees');
        BackupFilesystem::ensurePrivateDirectory($root.'/logs');
        BackupFilesystem::ensurePrivateDirectory($root.'/vendor');
        file_put_contents($root.'/ok.txt', 'ok');
        file_put_contents($root.'/employees/note.txt', 'note');
        file_put_contents($root.'/.env', 'SECRET=1');
        file_put_contents($root.'/.env.local', 'SECRET=1');
        file_put_contents($root.'/secret.key', 'secret');
        file_put_contents($root.'/logs/debug.txt', 'log');
        file_put_contents($root.'/vendor/package.txt', 'vendor');
        file_put_contents($root.'/work/current.bin', 'work');

        $collector = new BackupFileCollector;
        $collector->preflight([$relativeRoot], $root.'/work');
        $files = $collector->collect([$relativeRoot], $root.'/work');
        $relativePaths = array_column($files, 'relative');

        $this->assertSame([
            $relativeRoot.'/employees/note.txt',
            $relativeRoot.'/ok.txt',
        ], $relativePaths);

        foreach ($relativePaths as $relative) {
            $this->assertStringNotContainsString('.env', $relative);
            $this->assertStringNotContainsString('secret.key', $relative);
            $this->assertStringNotContainsString('/logs/', $relative);
            $this->assertStringNotContainsString('/vendor/', $relative);
            $this->assertStringNotContainsString('/work/', $relative);
        }
    }

    public function test_unsafe_root_paths_working_directory_overlap_and_duplicates_are_refused(): void
    {
        $collector = new BackupFileCollector;
        $root = 'tests/Fixtures/Audit/Backup/business';

        $this->assertThrowsBackup(fn () => $collector->preflight([], sys_get_temp_dir()));
        $this->assertThrowsBackup(fn () => $collector->preflight(['storage'], sys_get_temp_dir()));
        $this->assertThrowsBackup(fn () => $collector->preflight(['/etc/passwd'], sys_get_temp_dir()));
        $this->assertThrowsBackup(fn () => $collector->preflight(['../secret'], sys_get_temp_dir()));
        $this->assertThrowsBackup(fn () => $collector->preflight(['.env'], sys_get_temp_dir()));
        $this->assertThrowsBackup(fn () => $collector->preflight(['tests/Fixtures/Audit/Backup/inexistant'], sys_get_temp_dir()));
        $this->assertThrowsBackup(fn () => $collector->preflight([$root], base_path($root)));
        $this->assertThrowsBackup(fn () => $collector->collect([$root, $root], sys_get_temp_dir()));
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
