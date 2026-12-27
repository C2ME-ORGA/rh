<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupIndexService;
use App\Shared\Audit\Backup\BackupKeyRing;
use App\Shared\Audit\Backup\BackupObjectLayout;
use App\Shared\Audit\Backup\BackupReceiptService;
use App\Shared\Audit\Backup\BackupSignedDocument;
use App\Shared\Audit\Backup\BackupSigner;
use Tests\TestCase;

class BackupReceiptIndexTest extends TestCase
{
    private BackupObjectLayout $layout;

    private BackupReceiptService $receipts;

    private BackupIndexService $indexes;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $secret = substr($pair, 0, 64);
        $public = sodium_crypto_sign_publickey_from_secretkey($secret);

        config()->set([
            'app.env' => 'production',
            'audit.backup.master_key_id' => 'v1',
            'audit.backup.master_key' => base64_encode(hash('sha256', 'master', true)),
            'audit.backup.master_keys' => null,
            'audit.backup.signing_key_id' => 'v1',
            'audit.backup.signing_private_key' => base64_encode($secret),
            'audit.backup.signing_private_keys' => null,
            'audit.backup.signing_public_key' => base64_encode($public),
            'audit.backup.signing_public_keys' => null,
        ]);

        $documents = new BackupSignedDocument(new BackupSigner(new BackupKeyRing));
        $this->layout = new BackupObjectLayout;
        $this->receipts = new BackupReceiptService($documents, $this->layout);
        $this->indexes = new BackupIndexService($documents, $this->layout);
    }

    private function receiptPayload(string $backupId, string $createdAt, string $completedAt): array
    {
        return [
            'schema' => BackupReceiptService::SCHEMA,
            'backup_id' => $backupId,
            'environment' => 'production',
            'created_at_utc' => $createdAt,
            'completed_at_utc' => $completedAt,
            'manifest_sha256' => str_repeat('a', 64),
            'archive' => [
                'object_key' => $this->layout->objectKey($backupId, $createdAt),
                'ciphertext_size' => 4096,
                'ciphertext_sha256' => str_repeat('b', 64),
                's3_version_id' => 'version-objet-1',
            ],
            'encryption' => [
                'format' => 'C2MEBKUP',
                'version' => 1,
                'cipher' => 'AES-256-GCM',
                'kdf' => 'HKDF-SHA256',
                'key_id' => 'v1',
                'frame_size' => 67_108_864,
                'frame_count' => 1,
                'plaintext_size' => 4000,
            ],
            'database' => [
                'driver' => 'mysql',
                'server_version' => '8.4.0',
                'database' => 'rh_c2me',
                'entry' => 'database/dump.sql',
                'size' => 1200,
                'sha256' => str_repeat('c', 64),
                'includes_activity_log' => true,
            ],
            'files_count' => 2,
        ];
    }

    public function test_receipt_round_trip_and_validation_errors(): void
    {
        $backupId = '123e4567-e89b-42d3-a456-426614174000';
        $payload = $this->receiptPayload($backupId, '2026-12-23T10:00:00Z', '2026-12-23T10:05:00Z');
        $raw = $this->receipts->encode($payload);

        $decoded = $this->receipts->decode($raw);
        $this->assertSame($backupId, $decoded['backup_id']);
        $this->assertSame('production', $decoded['environment']);
        $this->assertSame($payload['archive']['object_key'], $decoded['archive']['object_key']);
        $this->assertSame(64, strlen(BackupReceiptService::digest($raw)));

        $invalidKey = $payload;
        $invalidKey['archive']['object_key'] = 'backups/autre/2026/12/'.$backupId.'/archive.c2me';
        $this->assertThrowsBackup(fn () => $this->receipts->validate($invalidKey));

        $invalidTimestamp = $payload;
        $invalidTimestamp['completed_at_utc'] = '2026-12-23T09:59:59Z';
        $this->assertThrowsBackup(fn () => $this->receipts->validate($invalidTimestamp));

        $invalidEncryption = $payload;
        $invalidEncryption['encryption']['cipher'] = 'AES-256-CBC';
        $this->assertThrowsBackup(fn () => $this->receipts->validate($invalidEncryption));

        $invalidDatabase = $payload;
        $invalidDatabase['database']['includes_activity_log'] = false;
        $this->assertThrowsBackup(fn () => $this->receipts->validate($invalidDatabase));

        $invalidFiles = $payload;
        $invalidFiles['files_count'] = -1;
        $this->assertThrowsBackup(fn () => $this->receipts->validate($invalidFiles));

        $tampered = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $tampered['payload']['files_count'] = 99;
        $encodedTampered = json_encode($tampered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertThrowsBackup(fn () => $this->receipts->decode($encodedTampered));
    }

    public function test_index_appends_sorts_deduplicates_and_rejects_tampering_or_wrong_environment(): void
    {
        $receiptOne = $this->receiptPayload(
            '123e4567-e89b-42d3-a456-426614174000',
            '2026-12-23T10:00:00Z',
            '2026-12-23T10:05:00Z',
        );
        $receiptTwo = $this->receiptPayload(
            '223e4567-e89b-42d3-a456-426614174000',
            '2026-12-24T10:00:00Z',
            '2026-12-24T10:05:00Z',
        );
        $entryOne = $this->indexes->entryFromReceipt(
            $receiptOne,
            $this->layout->receiptKey($receiptOne['backup_id'], $receiptOne['created_at_utc']),
            str_repeat('d', 64),
            'version-recu-1',
        );
        $entryTwo = $this->indexes->entryFromReceipt(
            $receiptTwo,
            $this->layout->receiptKey($receiptTwo['backup_id'], $receiptTwo['created_at_utc']),
            str_repeat('e', 64),
            'version-recu-2',
        );

        $index = $this->indexes->emptyPayload('2026-12-23T10:06:00Z');
        $index = $this->indexes->append($index, $entryTwo, '2026-12-24T10:06:00Z');
        $index = $this->indexes->append($index, $entryOne, '2026-12-24T10:07:00Z');

        $this->assertSame(
            [$receiptOne['backup_id'], $receiptTwo['backup_id']],
            array_column($index['entries'], 'backup_id'),
        );
        $raw = $this->indexes->encode($index);
        $decoded = $this->indexes->decode($raw);
        $this->assertCount(2, $decoded['entries']);
        $this->assertSame('2026-12-24T10:07:00Z', $decoded['updated_at_utc']);

        $this->assertThrowsBackup(fn () => $this->indexes->append($index, $entryOne, '2026-12-24T10:08:00Z'));

        $tamperedIndex = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $tamperedIndex['payload']['entries'][0]['files_count'] = 999;
        $tamperedRaw = json_encode($tamperedIndex, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertThrowsBackup(fn () => $this->indexes->decode($tamperedRaw));

        $badEntry = $entryOne;
        $badEntry['object_key'] = 'backups/production/2026/12/'.$receiptOne['backup_id'].'/archive.c2me?x=1';
        $this->assertThrowsBackup(fn () => $this->indexes->validateEntry($badEntry));

        config()->set('app.env', 'staging');
        $this->assertThrowsBackup(fn () => $this->indexes->decode($raw));

        $stagingReceipt = $receiptOne;
        $stagingReceipt['environment'] = 'staging';
        $this->assertThrowsBackup(fn () => $this->receipts->validate($stagingReceipt));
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
