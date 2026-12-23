<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Services\AuditBackupRestoreService;
use App\Shared\Audit\Services\AuditBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Fixtures\Audit\Backup\AuditBackupTestSupport;
use Tests\TestCase;

class AuditBackupRestoreTest extends TestCase
{
    use AuditBackupTestSupport;
    use RefreshDatabase;

    /** @var list<string> */
    private array $extraCleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditBackupEnvironment();
    }

    protected function tearDown(): void
    {
        $this->tearDownAuditBackupEnvironment();

        foreach (array_reverse($this->extraCleanup) as $path) {
            try {
                BackupFilesystem::deleteTree($path);
            } catch (\Throwable) {
                // Nettoyage de test best-effort.
            }
        }

        parent::tearDown();
    }

    private function isolatedTarget(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-restore-target-'.Str::random(12);
        $this->extraCleanup[] = $path;

        return $path;
    }

    public function test_restore_imports_backup_into_isolated_database_and_empty_files_directory(): void
    {
        $backup = $this->app->make(AuditBackupService::class)->run();
        $target = $this->isolatedTarget();
        $this->fakeStorage->calls = [];

        $result = $this->app->make(AuditBackupRestoreService::class)->restore(
            $backup->backupId,
            'audit_restore',
            $target,
        );

        $this->assertSame($backup->backupId, $result->backupId);
        $this->assertSame('audit_restore', $result->connection);
        $this->assertSame('rh_c2me_restore_test', $result->database);
        $this->assertSame($target, $result->filesDirectory);
        $this->assertSame(2, $result->filesCount);
        $this->assertSame($backup->manifestSha256, $result->manifestSha256);
        $this->assertCount(1, $this->fakeRestorer->restored);
        $this->assertSame('audit_restore', $this->fakeRestorer->restored[0]['connection']);
        $this->assertSame($this->fakeDumper->sql, $this->fakeRestorer->restored[0]['sql']);
        $this->assertSame(1, $this->fakeRestorer->auditLogChecks);
        $this->assertSame(
            file_get_contents(base_path($this->backupBusinessPath.'/employees/note.txt')),
            file_get_contents($target.'/'.$this->backupBusinessPath.'/employees/note.txt'),
        );
        $this->assertFileExists($target.'/'.$this->backupBusinessPath.'/employees/second.txt');
        $this->assertSame([], glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: []);

        $mutatingCalls = array_filter(
            $this->fakeStorage->calls,
            static fn (array $call): bool => in_array($call[0] ?? null, ['upload', 'upload-failed'], true),
        );
        $this->assertSame([], $mutatingCalls);
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertNothingSent();
    }

    public function test_restore_uses_configured_default_isolated_files_directory(): void
    {
        $restoreRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-restore-root-'.Str::random(12);
        $this->extraCleanup[] = $restoreRoot;
        config()->set('audit.backup.restore_files_dir', $restoreRoot);
        $backup = $this->app->make(AuditBackupService::class)->run();

        $result = $this->app->make(AuditBackupRestoreService::class)->restore($backup->backupId, 'audit_restore');

        $expected = $restoreRoot.DIRECTORY_SEPARATOR.$backup->backupId.DIRECTORY_SEPARATOR.'files';
        $this->assertSame($expected, $result->filesDirectory);
        $this->assertDirectoryExists($expected);
    }

    public function test_restore_refuses_live_application_or_nonempty_file_targets_and_bad_connections(): void
    {
        $backup = $this->app->make(AuditBackupService::class)->run();
        $service = $this->app->make(AuditBackupRestoreService::class);
        $this->fakeStorage->calls = [];

        $this->assertThrowsBackup(fn () => $service->restore($backup->backupId, 'audit_restore', base_path()));
        $this->assertThrowsBackup(fn () => $service->restore(
            $backup->backupId,
            'audit_restore',
            base_path('app'),
        ));
        $this->assertThrowsBackup(fn () => $service->restore(
            $backup->backupId,
            'audit_restore',
            base_path($this->backupBusinessPath),
        ));
        $this->assertThrowsBackup(fn () => $service->restore($backup->backupId, 'audit_restore', 'relatif/files'));

        $nonEmpty = $this->isolatedTarget();
        BackupFilesystem::ensurePrivateDirectory($nonEmpty);
        file_put_contents($nonEmpty.'/existing.txt', 'existant');
        $this->assertThrowsBackup(fn () => $service->restore($backup->backupId, 'audit_restore', $nonEmpty));

        $this->fakeRestorer->failAssertTarget = 'Restauration refusée : la cible correspond à la base de production.';
        $target = $this->isolatedTarget();
        $this->assertThrowsBackup(fn () => $service->restore($backup->backupId, 'audit_restore', $target));
        $this->fakeRestorer->failAssertTarget = null;

        $this->assertSame([], $this->fakeRestorer->restored);
        $this->assertSame([], $this->fakeStorage->calls);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupRestoreFailed
                && $mail->incident->action === 'audit.restore',
        );
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_restore_refuses_any_other_connection_even_when_empty_and_non_default(): void
    {
        $backup = $this->app->make(AuditBackupService::class)->run();
        $target = $this->isolatedTarget();
        $this->fakeStorage->calls = [];

        try {
            $this->app->make(AuditBackupRestoreService::class)->restore(
                $backup->backupId,
                'other_empty',
                $target,
            );
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('non autorisée', $exception->getMessage());
        }

        $this->assertSame([], $this->fakeRestorer->restored);
        $this->assertSame([], $this->fakeStorage->calls);
        $this->assertDirectoryDoesNotExist($target);
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupRestoreFailed,
        );
    }

    public function test_restore_verification_failure_does_not_touch_database_and_reports_restore_incident(): void
    {
        $backup = $this->app->make(AuditBackupService::class)->run();
        $target = $this->isolatedTarget();
        $this->fakeStorage->tamperLatest($backup->indexKey, '{"invalide":true}');
        $this->fakeStorage->calls = [];

        try {
            $this->app->make(AuditBackupRestoreService::class)->restore($backup->backupId, 'audit_restore', $target);
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException) {
            $this->assertTrue(true);
        }

        $this->assertSame([], $this->fakeRestorer->restored);
        $this->assertDirectoryDoesNotExist($target);
        $this->assertSame([], glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: []);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupRestoreFailed,
        );
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_restore_fails_if_activity_log_is_missing_after_import_and_never_recreates_it(): void
    {
        $backup = $this->app->make(AuditBackupService::class)->run();
        $target = $this->isolatedTarget();
        $this->fakeRestorer->auditLogPresent = false;

        try {
            $this->app->make(AuditBackupRestoreService::class)->restore($backup->backupId, 'audit_restore', $target);
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('activity_log', $exception->getMessage());
        }

        $this->assertCount(1, $this->fakeRestorer->restored);
        $this->assertSame(1, $this->fakeRestorer->auditLogChecks);
        $this->assertDirectoryDoesNotExist($target);
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupRestoreFailed,
        );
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
