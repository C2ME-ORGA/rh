<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Backup\BackupCipher;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupSignedDocument;
use App\Shared\Audit\Backup\BackupState;
use App\Shared\Audit\Backup\BackupStateStore;
use App\Shared\Audit\Data\AuditVerifiedBackup;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Services\AuditBackupService;
use App\Shared\Audit\Services\AuditBackupVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Fixtures\Audit\Backup\AuditBackupTestSupport;
use Tests\TestCase;

class AuditBackupWorkflowTest extends TestCase
{
    use AuditBackupTestSupport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditBackupEnvironment();
    }

    protected function tearDown(): void
    {
        $this->tearDownAuditBackupEnvironment();
        parent::tearDown();
    }

    public function test_backup_completes_full_state_sequence_encrypts_and_publishes_in_strict_order(): void
    {
        $service = $this->app->make(AuditBackupService::class);

        $result = $service->run();

        $this->assertSame(BackupState::Completed->value, $result->state);
        $this->assertSame('production', $result->environment);
        $this->assertSame(2, $result->filesCount);
        $this->assertSame('mysql', $result->databaseDriver);
        $this->assertSame('rh_c2me_test', $result->databaseName);
        $this->assertSame(1, $this->fakeDumper->dumpCalls);
        $this->assertSame(1, $this->fakeGate->pauseCalls);
        $this->assertSame(1, $this->fakeGate->resumeCalls);
        $this->assertSame(['pause', 'resume'], $this->fakeGate->events);
        $this->assertTrue($this->fakeGate->verifyResumed());

        $this->assertSame(['encrypted-backup', 'receipt', 'index'], $this->fakeStorage->uploadedKinds());
        $uploadObject = $this->fakeStorage->callPosition('upload', '/archive.c2me');
        $uploadReceipt = $this->fakeStorage->callPosition('upload', '/receipt.json');
        $uploadIndex = $this->fakeStorage->callPosition('upload', '/backups.json');
        $this->assertIsInt($uploadObject);
        $this->assertIsInt($uploadReceipt);
        $this->assertIsInt($uploadIndex);
        $this->assertLessThan($uploadReceipt, $uploadObject);
        $this->assertLessThan($uploadIndex, $uploadReceipt);

        $encrypted = $this->fakeStorage->latestContents($result->objectKey);
        $this->assertIsString($encrypted);
        $this->assertStringStartsWith(BackupCipher::MAGIC, $encrypted);
        $this->assertStringNotContainsString('Fichier métier de test', $encrypted);
        $this->assertStringNotContainsString('CREATE TABLE activity_log', $encrypted);
        $this->assertSame(hash('sha256', $encrypted), $result->ciphertextSha256);

        $state = (new BackupStateStore)->load($this->backupTempDir, $result->backupId);
        $this->assertSame(BackupState::Completed->value, $state['state']);
        $this->assertSame(BackupState::Completed->value, $result->state);
        $this->assertDirectoryDoesNotExist($this->backupTempDir.DIRECTORY_SEPARATOR.$result->backupId.DIRECTORY_SEPARATOR.'tmp');

        $remaining = array_values(array_diff(
            scandir($this->backupTempDir.DIRECTORY_SEPARATOR.$result->backupId) ?: [],
            ['.', '..'],
        ));
        $this->assertSame(['state.json'], $remaining);

        $receipt = json_decode($this->fakeStorage->latestContents($result->receiptKey) ?? '', true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(BackupSignedDocument::FORMAT, $receipt['format']);
        $index = json_decode($this->fakeStorage->latestContents($result->indexKey) ?? '', true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $index['payload']['entries']);

        $verified = $this->app->make(AuditBackupVerificationService::class)->verify($result->backupId);
        $this->assertInstanceOf(AuditVerifiedBackup::class, $verified);
        $this->assertSame($result->backupId, $verified->backupId);
        $this->assertSame($result->ciphertextSha256, $verified->ciphertextSha256);
        $this->assertSame($result->manifestSha256, $verified->manifestSha256);
        $this->assertSame(2, $verified->filesCount);
        $this->assertTrue($verified->manifest['database']['includes_activity_log']);
        $this->assertFileExists($verified->archivePath);
        $temporaryDirectory = $verified->workingDirectory;
        $this->app->make(AuditBackupVerificationService::class)->cleanup($verified);
        $this->assertDirectoryDoesNotExist($temporaryDirectory);

        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertNothingSent();
    }

    public function test_multiple_backups_accumulate_in_signed_index_without_deleting_versions(): void
    {
        $service = $this->app->make(AuditBackupService::class);
        $first = $service->run();
        $second = $service->run();

        $this->assertNotSame($first->backupId, $second->backupId);
        $versions = $this->fakeStorage->versions($second->indexKey);
        $this->assertCount(2, $versions);

        $index = $this->app->make(AuditBackupVerificationService::class)->listBackups();
        $this->assertCount(2, $index['entries']);
        $ids = array_column($index['entries'], 'backup_id');
        sort($ids);
        $expected = [$first->backupId, $second->backupId];
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_upload_failure_records_error_cleans_plaintext_resumes_application_and_alerts(): void
    {
        $this->fakeStorage->failUploadKind = 'encrypted-backup';

        try {
            $this->app->make(AuditBackupService::class)->run();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertSame('Téléversement S3 simulé en échec.', $exception->getMessage());
        }

        $directories = glob($this->backupTempDir.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
        $stateDirectories = array_values(array_filter(
            $directories,
            static fn (string $directory): bool => is_file($directory.DIRECTORY_SEPARATOR.'state.json'),
        ));
        $this->assertCount(1, $stateDirectories);
        $backupDirectory = $stateDirectories[0];
        $state = json_decode((string) file_get_contents($backupDirectory.DIRECTORY_SEPARATOR.'state.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(BackupState::Encrypted->value, $state['state']);
        $this->assertStringContainsString('Téléversement S3 simulé en échec.', $state['error']);
        $this->assertSame(['state.json'], array_values(array_diff(scandir($backupDirectory) ?: [], ['.', '..'])));
        $this->assertTrue($this->fakeGate->verifyResumed());
        $this->assertSame(1, $this->fakeGate->resumeCalls);
        $this->assertSame([], $this->fakeStorage->uploadedKinds());

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('ops@example.test')
                && $mail->incident->code === AuditIncidentCode::AuditBackupFailed
                && $mail->incident->action === 'audit.backup'
                && str_contains($mail->incident->summary, 'Téléversement S3 simulé'),
        );
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_remote_verification_mismatch_stops_before_receipt_and_preserves_uploaded_object(): void
    {
        $storage = $this->fakeStorage;
        $storage->afterUpload = static function (string $key, string $version, string $kind) use ($storage): void {
            if ($kind === 'encrypted-backup') {
                $original = $storage->latestContents($key) ?? '';
                $storage->tamperLatest($key, str_repeat('x', strlen($original)), false);
            }
        };

        try {
            $this->app->make(AuditBackupService::class)->run();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Empreinte distante', $exception->getMessage());
        }

        $directories = glob($this->backupTempDir.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
        $stateDirectories = array_values(array_filter(
            $directories,
            static fn (string $directory): bool => is_file($directory.DIRECTORY_SEPARATOR.'state.json'),
        ));
        $state = json_decode((string) file_get_contents($stateDirectories[0].DIRECTORY_SEPARATOR.'state.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(BackupState::Uploaded->value, $state['state']);
        $this->assertStringContainsString('Empreinte distante', $state['error']);
        $this->assertSame(['encrypted-backup'], $storage->uploadedKinds());
        $this->assertNotNull($storage->latestContents((string) $state['object_key']));
        $this->assertTrue($this->fakeGate->verifyResumed());

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupFailed,
        );
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_dump_failure_still_resumes_application_cleans_working_files_and_alerts(): void
    {
        $this->fakeDumper->failDump = true;

        try {
            $this->app->make(AuditBackupService::class)->run();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertSame('Dump SQL simulé en échec.', $exception->getMessage());
        }

        $this->assertSame(1, $this->fakeGate->pauseCalls);
        $this->assertSame(1, $this->fakeGate->resumeCalls);
        $this->assertTrue($this->fakeGate->verifyResumed());
        $this->assertSame([], $this->fakeStorage->uploadedKinds());

        $directories = glob($this->backupTempDir.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
        $stateDirectories = array_values(array_filter(
            $directories,
            static fn (string $directory): bool => is_file($directory.DIRECTORY_SEPARATOR.'state.json'),
        ));
        $state = json_decode((string) file_get_contents($stateDirectories[0].DIRECTORY_SEPARATOR.'state.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(BackupState::Initialized->value, $state['state']);
        $this->assertSame(['state.json'], array_values(array_diff(scandir($stateDirectories[0]) ?: [], ['.', '..'])));

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupFailed,
        );
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_successful_backup_exposes_operational_coherence_limits_in_result_and_state(): void
    {
        $this->fakeGate->operationalLimits = [
            'Requêtes HTTP en cours non drainées.',
            'Workers non vérifiés.',
        ];

        $result = $this->app->make(AuditBackupService::class)->run();

        $this->assertSame([
            'Requêtes HTTP en cours non drainées.',
            'Workers non vérifiés.',
        ], $result->coherenceLimits);
        $this->assertSame($result->coherenceLimits, $result->toArray()['coherence_limits']);

        $state = (new BackupStateStore)->load($this->backupTempDir, $result->backupId);
        $this->assertSame($result->coherenceLimits, $state['coherence_limits']);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_resume_failure_prevents_encryption_and_records_secondary_error(): void
    {
        $this->fakeDumper->failDump = true;
        $this->fakeGate->failResume = true;

        try {
            $this->app->make(AuditBackupService::class)->run();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Dump SQL simulé en échec.', $exception->getMessage());
        }

        $stateDirectory = $this->singleStateDirectory();
        $state = json_decode((string) file_get_contents($stateDirectory.DIRECTORY_SEPARATOR.'state.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(BackupState::Initialized->value, $state['state']);
        $this->assertStringContainsString('Dump SQL simulé en échec.', $state['error']);
        $this->assertStringContainsString('worker_resume: Reprise simulée en échec.', $state['error']);
        $this->assertSame([], $this->fakeStorage->uploadedKinds());
        $this->assertFalse($this->fakeGate->verifyResumed());
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupFailed,
        );
    }

    public function test_missing_configuration_fails_closed_and_reports_incident(): void
    {
        config()->set('audit.backup.include_paths', []);

        try {
            $this->app->make(AuditBackupService::class)->run();
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Aucun chemin', $exception->getMessage());
        }

        $this->assertSame(0, $this->fakeDumper->dumpCalls);
        $this->assertSame(0, $this->fakeGate->pauseCalls);
        $this->assertSame([], $this->fakeStorage->uploadedKinds());

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupFailed,
        );
        $this->assertDatabaseCount('activity_log', 0);
    }

    private function singleStateDirectory(): string
    {
        $directories = glob($this->backupTempDir.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
        $stateDirectories = array_values(array_filter(
            $directories,
            static fn (string $directory): bool => is_file($directory.DIRECTORY_SEPARATOR.'state.json'),
        ));
        $this->assertCount(1, $stateDirectories);

        return $stateDirectories[0];
    }
}
