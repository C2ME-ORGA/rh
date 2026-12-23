<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Backup\BackupRestoreTargetGuard;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupRestoreTargetGuardTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-guard-'.Str::random(12);
        BackupFilesystem::ensurePrivateDirectory($this->directory);
        config()->set('audit.backup.include_paths', ['tests/Fixtures/Audit/Backup/business']);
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

    public function test_nonexistent_destination_with_valid_parent_and_existing_empty_destination_are_allowed(): void
    {
        $guard = new BackupRestoreTargetGuard;
        $working = $this->directory.DIRECTORY_SEPARATOR.'work';
        BackupFilesystem::ensurePrivateDirectory($working);
        $parent = $this->directory.DIRECTORY_SEPARATOR.'parent';
        BackupFilesystem::ensurePrivateDirectory($parent);
        $target = $parent.DIRECTORY_SEPARATOR.'child'.DIRECTORY_SEPARATOR.'files';
        $expected = realpath($parent).DIRECTORY_SEPARATOR.'child'.DIRECTORY_SEPARATOR.'files';

        $resolved = $guard->resolveFilesDirectory($target, $this->backupId(), $working);

        $this->assertSame($expected, $resolved);
        $this->assertDirectoryDoesNotExist($resolved);

        BackupFilesystem::ensurePrivateDirectory($resolved);
        $this->assertSame($resolved, $guard->resolveFilesDirectory($target, $this->backupId(), $working));
    }

    public function test_relative_ambiguous_and_traversal_paths_are_refused(): void
    {
        $guard = new BackupRestoreTargetGuard;
        $working = $this->directory.DIRECTORY_SEPARATOR.'work';
        BackupFilesystem::ensurePrivateDirectory($working);
        $valid = $this->directory.DIRECTORY_SEPARATOR.'valid';

        foreach ([
            'relatif/files',
            './relatif/files',
            $this->directory.DIRECTORY_SEPARATOR.'../évasion',
            $this->directory.DIRECTORY_SEPARATOR.'parent//child',
            '//serveur/partage/files',
            'C:relatif',
            $this->directory.DIRECTORY_SEPARATOR."controle\x00invalide",
            $this->directory.DIRECTORY_SEPARATOR.'controle'."\x07".'invalide',
            $this->directory.DIRECTORY_SEPARATOR.'segment'.DIRECTORY_SEPARATOR.'.'.DIRECTORY_SEPARATOR.'invalide',
            '/',
        ] as $candidate) {
            $this->assertThrowsBackup(
                fn () => $guard->resolveFilesDirectory($candidate, $this->backupId(), $working),
            );
        }
    }

    public function test_application_live_paths_and_business_path_ancestor_are_refused(): void
    {
        $guard = new BackupRestoreTargetGuard;
        $working = $this->directory.DIRECTORY_SEPARATOR.'work';
        BackupFilesystem::ensurePrivateDirectory($working);

        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory(base_path(), $this->backupId(), $working),
            'Restauration refusée',
        );
        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory(base_path('app'), $this->backupId(), $working),
            'Restauration refusée',
        );
        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory(base_path('tests/Fixtures/Audit/Backup/business'), $this->backupId(), $working),
            'Restauration refusée',
        );
        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory(base_path('tests/Fixtures/Audit/Backup'), $this->backupId(), $working),
            'Restauration refusée',
        );
        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory($working, $this->backupId(), $working),
            'Restauration refusée',
        );
    }

    public function test_symbolic_parent_and_intermediate_component_are_refused(): void
    {
        $this->assertSymlinkSupported();

        $guard = new BackupRestoreTargetGuard;
        $working = $this->directory.DIRECTORY_SEPARATOR.'work';
        BackupFilesystem::ensurePrivateDirectory($working);
        $realParent = $this->directory.DIRECTORY_SEPARATOR.'real-parent';
        $intermediate = $this->directory.DIRECTORY_SEPARATOR.'intermediate';
        BackupFilesystem::ensurePrivateDirectory($realParent);
        BackupFilesystem::ensurePrivateDirectory($intermediate);
        $parentLink = $this->directory.DIRECTORY_SEPARATOR.'parent-link';
        $intermediateLink = $intermediate.DIRECTORY_SEPARATOR.'link';

        $this->assertTrue(symlink($realParent, $parentLink));
        $this->assertTrue(symlink($realParent, $intermediateLink));

        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory($parentLink.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'files', $this->backupId(), $working),
            'symbolique',
        );
        $this->assertThrowsBackup(
            fn () => $guard->resolveFilesDirectory($intermediateLink.DIRECTORY_SEPARATOR.'nested'.DIRECTORY_SEPARATOR.'files', $this->backupId(), $working),
            'symbolique',
        );
    }

    private function assertSymlinkSupported(): void
    {
        $probeTarget = $this->directory.DIRECTORY_SEPARATOR.'probe-target';
        $probeLink = $this->directory.DIRECTORY_SEPARATOR.'probe-link';
        BackupFilesystem::ensurePrivateDirectory($probeTarget);

        if (! @symlink($probeTarget, $probeLink)) {
            $this->markTestSkipped('La création de liens symboliques n’est pas autorisée sur cette plateforme.');
        }

        @unlink($probeLink);
    }

    private function backupId(): string
    {
        return '123e4567-e89b-42d3-a456-426614174000';
    }

    private function assertThrowsBackup(callable $callback, ?string $messagePart = null): void
    {
        try {
            $callback();
        } catch (BackupException $exception) {
            $this->addToAssertionCount(1);

            if ($messagePart !== null) {
                $this->assertStringContainsString($messagePart, $exception->getMessage());
            }

            return;
        }

        $this->fail('Une BackupException était attendue.');
    }
}
