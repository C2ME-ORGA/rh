<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupKeyRing;
use App\Shared\Audit\Backup\BackupSignedDocument;
use App\Shared\Audit\Backup\BackupSigner;
use Tests\TestCase;

class BackupSignerTest extends TestCase
{
    private string $publicKeyV1;

    private string $secretKeyV1;

    private string $publicKeyV2;

    private string $secretKeyV2;

    protected function setUp(): void
    {
        parent::setUp();

        $pairV1 = sodium_crypto_sign_keypair();
        $this->secretKeyV1 = substr($pairV1, 0, 64);
        $this->publicKeyV1 = sodium_crypto_sign_publickey_from_secretkey($this->secretKeyV1);
        $pairV2 = sodium_crypto_sign_keypair();
        $this->secretKeyV2 = substr($pairV2, 0, 64);
        $this->publicKeyV2 = sodium_crypto_sign_publickey_from_secretkey($this->secretKeyV2);

        config()->set([
            'audit.backup.master_key_id' => 'v1',
            'audit.backup.master_key' => base64_encode(hash('sha256', 'master-v1', true)),
            'audit.backup.master_keys' => null,
            'audit.backup.signing_key_id' => 'v1',
            'audit.backup.signing_private_key' => base64_encode($this->secretKeyV1),
            'audit.backup.signing_private_keys' => null,
            'audit.backup.signing_public_key' => base64_encode($this->publicKeyV1),
            'audit.backup.signing_public_keys' => null,
        ]);
    }

    public function test_keys_signing_verification_and_canonical_json(): void
    {
        $keys = new BackupKeyRing;
        $keys->assertReady();
        $signer = new BackupSigner($keys);
        $payload = ['z' => 'valeur', 'a' => ['b' => 1, 'a' => true]];

        $signature = $signer->sign($payload);

        $this->assertSame('v1', $signature['key_id']);
        $signer->verify($payload, $signature['signature'], 'v1');
        $this->assertSame('{"a":{"a":true,"b":1},"z":"valeur"}', $signer->canonicalJson($payload));

        $this->assertThrowsBackup(fn () => $signer->verify(['z' => 'altéré', 'a' => ['b' => 1, 'a' => true]], $signature['signature'], 'v1'));
        $this->assertThrowsBackup(fn () => $signer->verify($payload, $signature['signature'], 'inconnue'));
        $this->assertThrowsBackup(fn () => $signer->verify($payload, 'not-base64', 'v1'));
    }

    public function test_key_rotation_uses_active_private_key_and_verifies_public_key_maps(): void
    {
        config()->set([
            'audit.backup.signing_key_id' => 'v2',
            'audit.backup.signing_private_key' => null,
            'audit.backup.signing_private_keys' => json_encode([
                'v1' => base64_encode($this->secretKeyV1),
                'v2' => base64_encode($this->secretKeyV2),
            ], JSON_THROW_ON_ERROR),
            'audit.backup.signing_public_key' => null,
            'audit.backup.signing_public_keys' => json_encode([
                'v1' => base64_encode($this->publicKeyV1),
                'v2' => base64_encode($this->publicKeyV2),
            ], JSON_THROW_ON_ERROR),
        ]);

        $signer = new BackupSigner(new BackupKeyRing);
        $oldSignature = $signer->sign(['document' => 'ancien'], 'v1');
        $newSignature = $signer->sign(['document' => 'nouveau']);

        $this->assertSame('v1', $oldSignature['key_id']);
        $this->assertSame('v2', $newSignature['key_id']);
        $signer->verify(['document' => 'ancien'], $oldSignature['signature'], 'v1');
        $signer->verify(['document' => 'nouveau'], $newSignature['signature'], 'v2');

        config()->set([
            'audit.backup.signing_private_key' => null,
            'audit.backup.signing_private_keys' => null,
            'audit.backup.signing_public_key' => base64_encode($this->publicKeyV1),
        ]);
        $publicOnlySigner = new BackupSigner(new BackupKeyRing);
        $publicOnlySigner->verify(['document' => 'ancien'], $oldSignature['signature'], 'v1');
        $this->assertThrowsBackup(fn () => $publicOnlySigner->sign(['document' => 'impossible']));
    }

    public function test_single_active_keys_merge_with_rotation_maps_for_old_keys(): void
    {
        $masterV1 = hash('sha256', 'master-v1', true);
        $masterV2 = hash('sha256', 'master-v2', true);
        config()->set([
            'audit.backup.master_key_id' => 'v2',
            'audit.backup.master_key' => base64_encode($masterV2),
            'audit.backup.master_keys' => json_encode(['v1' => base64_encode($masterV1)], JSON_THROW_ON_ERROR),
            'audit.backup.signing_key_id' => 'v2',
            'audit.backup.signing_private_key' => base64_encode($this->secretKeyV2),
            'audit.backup.signing_private_keys' => json_encode(['v1' => base64_encode($this->secretKeyV1)], JSON_THROW_ON_ERROR),
            'audit.backup.signing_public_key' => base64_encode($this->publicKeyV2),
            'audit.backup.signing_public_keys' => json_encode(['v1' => base64_encode($this->publicKeyV1)], JSON_THROW_ON_ERROR),
        ]);

        $ring = new BackupKeyRing;
        $ring->assertReady();
        $signer = new BackupSigner($ring);

        $this->assertSame($masterV1, $ring->masterKey('v1'));
        $this->assertSame($masterV2, $ring->masterKey('v2'));
        $signatureV1 = $signer->sign(['document' => 'v1'], 'v1');
        $signatureV2 = $signer->sign(['document' => 'v2']);
        $signer->verify(['document' => 'v1'], $signatureV1['signature'], 'v1');
        $signer->verify(['document' => 'v2'], $signatureV2['signature'], 'v2');

        config()->set([
            'audit.backup.signing_private_key' => null,
            'audit.backup.signing_private_keys' => null,
            'audit.backup.signing_public_key' => base64_encode($this->publicKeyV2),
        ]);
        $publicOnly = new BackupKeyRing;
        $this->assertSame($this->publicKeyV2, $publicOnly->signingPublicKey('v2'));
        $this->assertSame($this->publicKeyV1, $publicOnly->signingPublicKey('v1'));
        $this->assertSame($masterV1, $publicOnly->masterKey('v1'));
        $this->assertSame($masterV2, $publicOnly->masterKey('v2'));
    }

    public function test_invalid_or_mismatched_key_configuration_is_rejected(): void
    {
        config()->set('audit.backup.master_key', base64_encode('trop-court'));
        $this->assertThrowsBackup(fn () => (new BackupKeyRing)->assertReady());

        config()->set('audit.backup.master_key', base64_encode(hash('sha256', 'master-v1', true)));
        config()->set('audit.backup.signing_public_key', base64_encode($this->publicKeyV2));
        $this->assertThrowsBackup(fn () => (new BackupKeyRing)->assertReady());

        config()->set('audit.backup.signing_public_key', base64_encode($this->publicKeyV1));
        config()->set('audit.backup.signing_private_key', base64_encode($this->secretKeyV1));
        config()->set('audit.backup.master_keys', '{invalide');
        $this->assertThrowsBackup(fn () => (new BackupKeyRing)->masterKey('v1'));
    }

    public function test_signed_document_is_canonical_and_tampering_is_rejected(): void
    {
        $documents = new BackupSignedDocument(new BackupSigner(new BackupKeyRing));
        $raw = $documents->encode(['b' => 2, 'a' => 1]);

        $this->assertSame(['a' => 1, 'b' => 2], $documents->decode($raw));

        $withWhitespace = $raw."\n";
        $this->assertThrowsBackup(fn () => $documents->decode($withWhitespace));

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $decoded['payload']['a'] = 9;
        $tampered = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->assertThrowsBackup(fn () => $documents->decode($tampered));

        $missing = $documents->encode(['a' => 1]);
        $decodedMissing = json_decode($missing, true, 512, JSON_THROW_ON_ERROR);
        $decodedMissing['format'] = 'autre-format';
        $wrongFormat = json_encode($decodedMissing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->assertThrowsBackup(fn () => $documents->decode($wrongFormat));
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
