<?php

namespace Tests\Fixtures\Audit\Backup;

use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Contracts\BackupApplicationGate;
use App\Shared\Audit\Contracts\BackupDatabaseDumper;
use App\Shared\Audit\Contracts\BackupDatabaseRestorer;
use App\Shared\Audit\Contracts\BackupStorage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * @mixin TestCase
 */
trait AuditBackupTestSupport
{
    protected string $backupTempDir;

    protected FakeBackupStorage $fakeStorage;

    protected FakeBackupDatabaseDumper $fakeDumper;

    protected FakeBackupApplicationGate $fakeGate;

    protected FakeBackupDatabaseRestorer $fakeRestorer;

    protected string $backupBusinessPath = 'tests/Fixtures/Audit/Backup/business';

    protected function setUpAuditBackupEnvironment(): void
    {
        $this->backupTempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-backup-api-'.Str::random(12);
        BackupFilesystem::ensurePrivateDirectory($this->backupTempDir);

        $pair = sodium_crypto_sign_keypair();
        $secret = substr($pair, 0, 64);
        $public = sodium_crypto_sign_publickey_from_secretkey($secret);

        config()->set([
            'app.env' => 'production',
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => ['ops@example.test'],
            'audit.backup.working_dir' => $this->backupTempDir,
            'audit.backup.min_free_bytes' => 0,
            'audit.backup.frame_size' => 4096,
            'audit.backup.max_plaintext_bytes' => 1_099_511_627_776,
            'audit.backup.include_paths' => [$this->backupBusinessPath],
            'audit.backup.master_key_id' => 'v1',
            'audit.backup.master_key' => base64_encode(random_bytes(32)),
            'audit.backup.master_keys' => null,
            'audit.backup.signing_key_id' => 'v1',
            'audit.backup.signing_private_key' => base64_encode($secret),
            'audit.backup.signing_private_keys' => null,
            'audit.backup.signing_public_key' => base64_encode($public),
            'audit.backup.signing_public_keys' => null,
            'audit.backup.restore_connection' => 'audit_restore',
            'audit.backup.restore_files_dir' => $this->backupTempDir.DIRECTORY_SEPARATOR.'restore',
        ]);

        $this->fakeStorage = new FakeBackupStorage;
        $this->fakeDumper = new FakeBackupDatabaseDumper;
        $this->fakeGate = new FakeBackupApplicationGate;
        $this->fakeRestorer = new FakeBackupDatabaseRestorer;

        $this->app->instance(BackupStorage::class, $this->fakeStorage);
        $this->app->instance(BackupDatabaseDumper::class, $this->fakeDumper);
        $this->app->instance(BackupApplicationGate::class, $this->fakeGate);
        $this->app->instance(BackupDatabaseRestorer::class, $this->fakeRestorer);

        Mail::fake();
    }

    protected function tearDownAuditBackupEnvironment(): void
    {
        try {
            BackupFilesystem::deleteTree($this->backupTempDir);
        } catch (\Throwable) {
            // Nettoyage de test best-effort.
        }
    }
}
