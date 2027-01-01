<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationNativePayloadMigrator;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NotificationNativePayloadMigratorTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => $this->encodedKey('m'),
            'app.previous_keys' => [],
        ]);
        $this->resetEncrypter();
    }

    private function encodedKey(string $byte): string
    {
        return 'base64:'.base64_encode(str_repeat($byte, 32));
    }

    private function resetEncrypter(): void
    {
        $this->app->forgetInstance('encrypter');
        $this->app->forgetInstance(Encrypter::class);
        $this->app->forgetInstance(\Illuminate\Contracts\Encryption\Encrypter::class);
        $this->app->forgetInstance(StringEncrypter::class);
        $this->app->forgetInstance(NotificationPayloadCipher::class);
        $this->app->forgetInstance(NotificationNativePayloadMigrator::class);
        $this->app->forgetInstance(NotificationRegistry::class);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertRawNotification(string $id, string $data): void
    {
        $now = now();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'employees.contract_expiring',
            'notifiable_type' => User::class,
            'notifiable_id' => 42,
            'data' => $data,
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function notificationData(string $id): string
    {
        $value = DB::table('notifications')->where('id', $id)->value('data');

        $this->assertIsString($value);

        return $value;
    }

    public function test_migrator_encrypts_legacy_rows_preserves_encrypted_rows_and_restores_plaintext(): void
    {
        $cipher = $this->app->make(NotificationPayloadCipher::class);
        $migrator = $this->app->make(NotificationNativePayloadMigrator::class);

        $legacyPayload = [
            'title' => 'Titre historique',
            'body' => 'Corps historique',
            'action_label' => 'Ouvrir',
            'action_url' => '/admin/employees',
        ];
        $alreadyEncryptedPayload = [
            'title' => 'Déjà chiffré',
            'body' => 'Contenu déjà protégé',
            'action_label' => null,
            'action_url' => null,
        ];

        $legacyId = '00000000-0000-4000-8000-000000000001';
        $encryptedId = '00000000-0000-4000-8000-000000000002';

        $this->insertRawNotification(
            $legacyId,
            json_encode($legacyPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        $alreadyEncrypted = $cipher->encrypt($alreadyEncryptedPayload);
        $this->insertRawNotification($encryptedId, $alreadyEncrypted);

        $migrator->encryptExistingRows();

        $encryptedLegacy = $this->notificationData($legacyId);
        $this->assertStringNotContainsString('Titre historique', $encryptedLegacy);
        $this->assertStringNotContainsString('Corps historique', $encryptedLegacy);
        $this->assertTrue($cipher->isEncryptedEnvelope($encryptedLegacy));
        $this->assertSame($legacyPayload, $cipher->decrypt($encryptedLegacy));
        $this->assertSame($alreadyEncrypted, $this->notificationData($encryptedId));

        $migrator->encryptExistingRows();
        $this->assertSame($encryptedLegacy, $this->notificationData($legacyId));
        $this->assertSame($alreadyEncrypted, $this->notificationData($encryptedId));

        $migrator->restorePlaintextRows();

        $restoredLegacy = $this->notificationData($legacyId);
        $restoredEncrypted = $this->notificationData($encryptedId);

        $this->assertFalse($cipher->isEncryptedEnvelope($restoredLegacy));
        $this->assertFalse($cipher->isEncryptedEnvelope($restoredEncrypted));
        $this->assertSame($legacyPayload, json_decode($restoredLegacy, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($alreadyEncryptedPayload, json_decode($restoredEncrypted, true, 512, JSON_THROW_ON_ERROR));

        $migrator->restorePlaintextRows();
        $this->assertSame($restoredLegacy, $this->notificationData($legacyId));
        $this->assertSame($restoredEncrypted, $this->notificationData($encryptedId));
    }

    public function test_migrator_preflight_failure_leaves_all_rows_unchanged(): void
    {
        $migrator = $this->app->make(NotificationNativePayloadMigrator::class);

        $validId = '00000000-0000-4000-8000-000000000011';
        $invalidId = '00000000-0000-4000-8000-000000000012';
        $validData = json_encode(['title' => 'Valide'], JSON_THROW_ON_ERROR);
        $invalidData = '{"title":';

        $this->insertRawNotification($validId, $validData);
        $this->insertRawNotification($invalidId, $invalidData);

        try {
            $migrator->encryptExistingRows();
            $this->fail('Une ligne invalide doit annuler la migration avant toute écriture.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La migration de chiffrement des notifications a échoué.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($validData, $this->notificationData($validId));
        $this->assertSame($invalidData, $this->notificationData($invalidId));
    }

    public function test_migrator_preflight_rejects_unsupported_envelope_without_overwrite(): void
    {
        $migrator = $this->app->make(NotificationNativePayloadMigrator::class);

        $validId = '00000000-0000-4000-8000-000000000015';
        $unsupportedId = '00000000-0000-4000-8000-000000000016';
        $validData = json_encode(['title' => 'Valide'], JSON_THROW_ON_ERROR);
        $unsupportedEnvelope = '{"format":"c2me-notification-payload","version":99,"ciphertext":"abc"}';

        $this->insertRawNotification($validId, $validData);
        $this->insertRawNotification($unsupportedId, $unsupportedEnvelope);

        try {
            $migrator->encryptExistingRows();
            $this->fail('Une enveloppe de version inconnue doit annuler la migration.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La migration de chiffrement des notifications a échoué.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($validData, $this->notificationData($validId));
        $this->assertSame($unsupportedEnvelope, $this->notificationData($unsupportedId));
    }

    public function test_migrator_rollback_failure_leaves_all_rows_unchanged(): void
    {
        $cipher = $this->app->make(NotificationPayloadCipher::class);
        $migrator = $this->app->make(NotificationNativePayloadMigrator::class);

        $validId = '00000000-0000-4000-8000-000000000021';
        $corruptedId = '00000000-0000-4000-8000-000000000022';
        $validEncrypted = $cipher->encrypt(['title' => 'Chiffré valide']);
        $corruptedEncrypted = '{"format":"c2me-notification-payload","version":1,"ciphertext":"corrupted"}';

        $this->insertRawNotification($validId, $validEncrypted);
        $this->insertRawNotification($corruptedId, $corruptedEncrypted);

        try {
            $migrator->restorePlaintextRows();
            $this->fail('Une ligne corrompue doit annuler le rollback avant toute écriture.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La migration de chiffrement des notifications a échoué.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($validEncrypted, $this->notificationData($validId));
        $this->assertSame($corruptedEncrypted, $this->notificationData($corruptedId));
    }

    public function test_migrator_rollback_fails_without_overwrite_when_previous_key_is_missing(): void
    {
        $firstKey = $this->encodedKey('q');
        $secondKey = $this->encodedKey('r');

        config()->set([
            'app.key' => $firstKey,
            'app.previous_keys' => [],
        ]);
        $this->resetEncrypter();

        $cipher = $this->app->make(NotificationPayloadCipher::class);
        $rowId = '00000000-0000-4000-8000-000000000031';
        $encrypted = $cipher->encrypt(['title' => 'Titre avec ancienne clé']);
        $this->insertRawNotification($rowId, $encrypted);

        config()->set([
            'app.key' => $secondKey,
            'app.previous_keys' => [],
        ]);
        $this->resetEncrypter();

        $migrator = $this->app->make(NotificationNativePayloadMigrator::class);

        try {
            $migrator->restorePlaintextRows();
            $this->fail('Sans clé précédente, le rollback doit échouer sans écraser les lignes.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La migration de chiffrement des notifications a échoué.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($encrypted, $this->notificationData($rowId));
    }
}
