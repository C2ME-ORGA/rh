<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupCipher;
use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupCipherTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-cipher-'.Str::random(12);
        BackupFilesystem::ensurePrivateDirectory($this->directory);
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

    private function masterKey(): string
    {
        return hash('sha256', 'clé-maîtresse-de-test', true);
    }

    private function backupId(): string
    {
        return '123e4567-e89b-42d3-a456-426614174000';
    }

    public function test_multi_frame_round_trip_and_authenticated_metadata(): void
    {
        $plaintext = random_bytes(250);
        $source = $this->directory.'/source.bin';
        $ciphertext = $this->directory.'/archive.c2me';
        $decrypted = $this->directory.'/decrypted.bin';
        file_put_contents($source, $plaintext);
        $manifestHash = hash('sha256', 'manifeste-de-test', true);
        $cipher = new BackupCipher(64);

        $encryption = $cipher->encryptFile(
            $source,
            $ciphertext,
            $this->backupId(),
            'v1',
            $this->masterKey(),
            $manifestHash,
        );

        $this->assertSame(4, $encryption['block_count']);
        $this->assertSame(250, $encryption['plaintext_size']);
        $this->assertSame('v1', $encryption['key_id']);
        $this->assertSame(64, $encryption['frame_size']);
        $this->assertSame(hash_file('sha256', $ciphertext), $encryption['sha256']);
        $this->assertSame(filesize($ciphertext), $encryption['size']);
        $raw = file_get_contents($ciphertext);
        $this->assertIsString($raw);
        $this->assertSame(BackupCipher::MAGIC, substr($raw, 0, 8));
        $this->assertSame(BackupCipher::FORMAT_VERSION, (int) (unpack('n', substr($raw, 8, 2))[1] ?? 0));
        $this->assertSame(0, (int) (unpack('n', substr($raw, 10, 2))[1] ?? -1));
        $this->assertSame(124, (int) (unpack('N', substr($raw, 12, 4))[1] ?? 0));

        $decryption = $cipher->decryptFile($ciphertext, $decrypted, $this->masterKey());

        $this->assertSame($plaintext, file_get_contents($decrypted));
        $this->assertSame($this->backupId(), $decryption['backup_id']);
        $this->assertSame('v1', $decryption['key_id']);
        $this->assertSame(bin2hex($manifestHash), $decryption['manifest_sha256']);
        $this->assertSame(250, $decryption['plaintext_size']);
        $this->assertSame(4, $decryption['block_count']);
        $this->assertSame(64, $decryption['frame_size']);
        $this->assertSame(hash('sha256', $plaintext), $decryption['sha256']);
    }

    public function test_two_encryptions_of_same_source_are_different(): void
    {
        $source = $this->directory.'/source.bin';
        $first = $this->directory.'/first.c2me';
        $second = $this->directory.'/second.c2me';
        $firstOut = $this->directory.'/first.out';
        $secondOut = $this->directory.'/second.out';
        file_put_contents($source, 'données sensibles de test');
        $cipher = new BackupCipher(8);

        $cipher->encryptFile($source, $first, $this->backupId(), 'v1', $this->masterKey(), hash('sha256', 'm', true));
        $cipher->encryptFile($source, $second, $this->backupId(), 'v1', $this->masterKey(), hash('sha256', 'm', true));

        $firstBytes = file_get_contents($first);
        $secondBytes = file_get_contents($second);
        $this->assertIsString($firstBytes);
        $this->assertIsString($secondBytes);
        $this->assertNotSame($firstBytes, $secondBytes);

        $cipher->decryptFile($first, $firstOut, $this->masterKey());
        $cipher->decryptFile($second, $secondOut, $this->masterKey());
        $this->assertSame('données sensibles de test', file_get_contents($firstOut));
        $this->assertSame('données sensibles de test', file_get_contents($secondOut));
    }

    public function test_empty_file_uses_zero_frames_and_round_trips(): void
    {
        $source = $this->directory.'/empty.bin';
        $ciphertext = $this->directory.'/empty.c2me';
        $decrypted = $this->directory.'/empty.out';
        file_put_contents($source, '');
        $cipher = new BackupCipher(64);

        $encryption = $cipher->encryptFile(
            $source,
            $ciphertext,
            $this->backupId(),
            'v1',
            $this->masterKey(),
            hash('sha256', 'm', true),
        );

        $this->assertSame(0, $encryption['block_count']);
        $this->assertSame(0, $encryption['plaintext_size']);

        $decryption = $cipher->decryptFile($ciphertext, $decrypted, $this->masterKey());
        $this->assertSame(0, $decryption['size']);
        $this->assertSame('', file_get_contents($decrypted));
    }

    public function test_wrong_key_tampering_truncation_and_trailing_bytes_are_rejected(): void
    {
        $source = $this->directory.'/source.bin';
        $ciphertext = $this->directory.'/archive.c2me';
        $output = $this->directory.'/out.bin';
        file_put_contents($source, random_bytes(200));
        $cipher = new BackupCipher(50);
        $cipher->encryptFile($source, $ciphertext, $this->backupId(), 'v1', $this->masterKey(), hash('sha256', 'm', true));
        $raw = file_get_contents($ciphertext);
        $this->assertIsString($raw);

        $this->assertThrowsBackup(fn () => $cipher->decryptFile($ciphertext, $output, hash('sha256', 'autre', true)));

        $tampered = $this->directory.'/tampered.c2me';
        $altered = $raw;
        $altered[strlen($altered) - 5] = chr(ord($altered[strlen($altered) - 5]) ^ 0xFF);
        file_put_contents($tampered, $altered);
        $this->assertThrowsBackup(fn () => $cipher->decryptFile($tampered, $output, $this->masterKey()));

        $headerTampered = $this->directory.'/header-tampered.c2me';
        $altered = $raw;
        $altered[40] = chr(ord($altered[40]) ^ 0xFF);
        file_put_contents($headerTampered, $altered);
        $this->assertThrowsBackup(fn () => $cipher->decryptFile($headerTampered, $output, $this->masterKey()));

        $truncated = $this->directory.'/truncated.c2me';
        file_put_contents($truncated, substr($raw, 0, -10));
        $this->assertThrowsBackup(fn () => $cipher->decryptFile($truncated, $output, $this->masterKey()));

        $trailing = $this->directory.'/trailing.c2me';
        file_put_contents($trailing, $raw.'x');
        $this->assertThrowsBackup(fn () => $cipher->decryptFile($trailing, $output, $this->masterKey()));
    }

    public function test_configuration_master_key_manifest_and_plaintext_caps_are_enforced(): void
    {
        $this->assertThrowsBackup(fn () => new BackupCipher(BackupCipher::MAX_FRAME_SIZE + 1));
        $this->assertThrowsBackup(fn () => new BackupCipher(64, BackupCipher::MAX_PLAINTEXT_BYTES + 1));
        $this->assertThrowsBackup(fn () => new BackupCipher(0));

        $source = $this->directory.'/source.bin';
        file_put_contents($source, str_repeat('a', 11));
        $cipher = new BackupCipher(8, 10);
        $destination = $this->directory.'/archive.c2me';

        $this->assertThrowsBackup(fn () => $cipher->encryptFile(
            $source,
            $destination,
            $this->backupId(),
            'v1',
            $this->masterKey(),
            hash('sha256', 'm', true),
        ));
        $this->assertFileDoesNotExist($destination);

        $small = new BackupCipher(8, 20);
        $this->assertThrowsBackup(fn () => $small->encryptFile(
            $source,
            $destination,
            $this->backupId(),
            'v1',
            'clé-trop-courte',
            hash('sha256', 'm', true),
        ));
        $this->assertThrowsBackup(fn () => $small->encryptFile(
            $source,
            $destination,
            $this->backupId(),
            'v1',
            $this->masterKey(),
            'empreinte-invalide',
        ));
        $this->assertThrowsBackup(fn () => $small->encryptFile(
            $source,
            $destination,
            'identifiant-invalide',
            'v1',
            $this->masterKey(),
            hash('sha256', 'm', true),
        ));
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
