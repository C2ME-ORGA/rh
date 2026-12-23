<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupReceiptService;
use App\Shared\Audit\Services\AuditBackupService;
use App\Shared\Audit\Services\AuditBackupVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\Audit\Backup\AuditBackupTestSupport;
use Tests\TestCase;

class AuditBackupVerificationTest extends TestCase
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

    public function test_tampered_index_is_rejected_without_leaving_temporary_verification_files(): void
    {
        $result = $this->app->make(AuditBackupService::class)->run();
        $original = $this->fakeStorage->latestContents($result->indexKey);
        $this->assertIsString($original);
        $tampered = str_replace('"files_count":2', '"files_count":99', $original);
        $this->assertNotSame($original, $tampered);
        $this->fakeStorage->tamperLatest($result->indexKey, $tampered);

        $verification = $this->app->make(AuditBackupVerificationService::class);
        $this->assertThrowsBackup(fn () => $verification->listBackups());
        $this->assertThrowsBackup(fn () => $verification->verify($result->backupId));

        $temporaryDirectories = glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: [];
        $this->assertSame([], $temporaryDirectories);
    }

    public function test_receipt_with_valid_signature_but_wrong_digest_is_rejected(): void
    {
        $result = $this->app->make(AuditBackupService::class)->run();
        $raw = $this->fakeStorage->latestContents($result->receiptKey);
        $this->assertIsString($raw);
        $receipts = $this->app->make(BackupReceiptService::class);
        $payload = $receipts->decode($raw);
        $payload['files_count'] = 1;
        $resigned = $receipts->encode($payload);
        $this->fakeStorage->tamperLatest($result->receiptKey, $resigned);

        try {
            $this->app->make(AuditBackupVerificationService::class)->verify($result->backupId);
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Empreinte du reçu incohérente', $exception->getMessage());
        }

        $this->assertSame([], glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: []);
    }

    public function test_remote_body_mismatch_wrong_master_key_and_download_failure_are_rejected(): void
    {
        $result = $this->app->make(AuditBackupService::class)->run();
        $verification = $this->app->make(AuditBackupVerificationService::class);
        $original = $this->fakeStorage->latestContents($result->objectKey);
        $this->assertIsString($original);
        $this->fakeStorage->tamperLatest($result->objectKey, str_repeat('z', strlen($original)), false);

        $this->assertThrowsBackup(fn () => $verification->verify($result->backupId));

        // Restaure un objet valide puis fait échouer le téléchargement.
        $this->fakeStorage->tamperLatest($result->objectKey, $original, false);
        $this->fakeStorage->failDownloadKeyPart = 'archive.c2me';
        $this->assertThrowsBackup(fn () => $verification->verify($result->backupId));
        $this->fakeStorage->failDownloadKeyPart = null;

        config()->set('audit.backup.master_key', base64_encode(random_bytes(32)));

        try {
            $verification->verify($result->backupId);
            $this->fail('Une BackupException était attendue.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('Authentification', $exception->getMessage());
        }

        $this->assertSame([], glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: []);
    }

    public function test_unknown_backup_id_and_missing_index_are_rejected(): void
    {
        $verification = $this->app->make(AuditBackupVerificationService::class);
        $absent = $verification->listBackups();

        $this->assertSame('absent', $absent['status']);
        $this->assertSame('production', $absent['environment']);
        $this->assertNull($absent['updated_at_utc']);
        $this->assertSame([], $absent['entries']);
        $this->assertThrowsBackup(fn () => $verification->verify('123e4567-e89b-42d3-a456-426614174000'));

        $result = $this->app->make(AuditBackupService::class)->run();
        $published = $verification->listBackups();
        $this->assertSame('published', $published['status']);
        $this->assertIsString($published['updated_at_utc']);
        $this->assertCount(1, $published['entries']);
        $this->assertThrowsBackup(fn () => $verification->verify('223e4567-e89b-42d3-a456-426614174000'));
        $this->assertNotSame($result->backupId, '223e4567-e89b-42d3-a456-426614174000');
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
