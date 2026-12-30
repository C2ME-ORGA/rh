<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Models\EncryptedDatabaseNotification;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationNativePayloadMigrator;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

class NotificationNativeEncryptionTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => $this->encodedKey('n'),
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

    public function test_native_notification_is_encrypted_at_rest_and_decrypted_transparently(): void
    {
        $recipient = $this->createRecipient('alice.encrypted@example.test');

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: 'Titre interne confidentiel',
            body: 'Corps interne confidentiel',
            actionLabel: 'Ouvrir',
            actionUrl: '/admin/employees',
        ));

        $raw = DB::table('notifications')->first();
        $this->assertNotNull($raw);
        $this->assertIsString($raw->data);

        $this->assertStringNotContainsString('Titre interne confidentiel', $raw->data);
        $this->assertStringNotContainsString('Corps interne confidentiel', $raw->data);
        $this->assertStringNotContainsString('alice.encrypted@example.test', $raw->data);

        $envelope = json_decode($raw->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(NotificationPayloadCipher::FORMAT, $envelope['format']);
        $this->assertSame(NotificationPayloadCipher::VERSION, $envelope['version']);
        $this->assertIsString($envelope['ciphertext']);

        $notification = $recipient->notifications()->firstOrFail();
        $this->assertInstanceOf(EncryptedDatabaseNotification::class, $notification);
        $this->assertSame([
            'title' => 'Titre interne confidentiel',
            'body' => 'Corps interne confidentiel',
            'action_label' => 'Ouvrir',
            'action_url' => '/admin/employees',
        ], $notification->data);

        $unread = $recipient->unreadNotifications()->firstOrFail();
        $this->assertInstanceOf(EncryptedDatabaseNotification::class, $unread);
        $this->assertSame($notification->data, $unread->data);

        $notification->markAsRead();
        $this->assertNotNull($notification->read_at);
        $this->assertSame(1, $recipient->readNotifications()->count());
        $this->assertSame($raw->data, DB::table('notifications')->value('data'));

        $notification->markAsUnread();
        $this->assertNull($notification->read_at);
        $this->assertSame(0, $recipient->readNotifications()->count());
        $this->assertSame($raw->data, DB::table('notifications')->value('data'));
    }

    public function test_previous_application_key_decrypts_existing_native_notification(): void
    {
        $firstKey = $this->encodedKey('o');
        $secondKey = $this->encodedKey('p');

        config()->set([
            'app.key' => $firstKey,
            'app.previous_keys' => [],
        ]);
        $this->resetEncrypter();

        $recipient = $this->createRecipient();
        $this->dispatch($this->request(userId: $recipient->id));

        $rawBefore = DB::table('notifications')->value('data');

        config()->set([
            'app.key' => $secondKey,
            'app.previous_keys' => [$firstKey],
        ]);
        $this->resetEncrypter();

        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame('Titre de la notification', $notification->data['title']);

        config()->set([
            'app.key' => $secondKey,
            'app.previous_keys' => [],
        ]);
        $this->resetEncrypter();

        $notificationWithoutPreviousKey = $recipient->notifications()->firstOrFail();

        try {
            $notificationWithoutPreviousKey->data;
            $this->fail('Sans clé précédente, le déchiffrement doit échouer.');
        } catch (NotificationCryptographicException $exception) {
            $this->assertSame(
                'Le déchiffrement des notifications est indisponible.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($rawBefore, DB::table('notifications')->value('data'));
    }

    public function test_maximum_contract_payload_fits_encrypted_native_column(): void
    {
        $recipient = $this->createRecipient();
        $title = str_repeat('😀', 160);
        $body = str_repeat('😀', 4000);
        $actionLabel = str_repeat('é', 100);
        $actionUrl = 'https://rh.test/'.str_repeat('a', 2032);

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: $title,
            body: $body,
            actionLabel: $actionLabel,
            actionUrl: $actionUrl,
        ));

        $raw = DB::table('notifications')->value('data');
        $this->assertIsString($raw);
        $this->assertLessThan(65535, strlen($raw));

        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame($title, $notification->data['title']);
        $this->assertSame($body, $notification->data['body']);
        $this->assertSame($actionLabel, $notification->data['action_label']);
        $this->assertSame($actionUrl, $notification->data['action_url']);
    }

    public function test_corrupted_or_plaintext_native_payload_is_rejected_without_overwriting_it(): void
    {
        $recipient = $this->createRecipient();
        $this->dispatch($this->request(userId: $recipient->id));

        $raw = DB::table('notifications')->first();
        $this->assertNotNull($raw);

        $corrupted = '{"format":"c2me-notification-payload","version":1,"ciphertext":"corrupted"}';
        DB::table('notifications')->where('id', $raw->id)->update(['data' => $corrupted]);

        $notification = $recipient->notifications()->firstOrFail();

        try {
            $notification->data;
            $this->fail('Un payload corrompu doit être refusé.');
        } catch (NotificationCryptographicException $exception) {
            $this->assertStringNotContainsString('corrupted', $exception->getMessage());
            $this->assertStringNotContainsString('Titre', $exception->getMessage());
        }

        $this->assertSame($corrupted, DB::table('notifications')->where('id', $raw->id)->value('data'));

        $plaintext = json_encode([
            'title' => 'Titre en clair',
            'body' => 'Corps en clair',
            'action_label' => null,
            'action_url' => null,
        ], JSON_THROW_ON_ERROR);
        DB::table('notifications')->where('id', $raw->id)->update(['data' => $plaintext]);

        $plaintextNotification = $recipient->notifications()->firstOrFail();

        try {
            $plaintextNotification->data;
            $this->fail('Un payload en clair ne doit plus être accepté par le cast chiffré.');
        } catch (NotificationCryptographicException $exception) {
            $this->assertSame(
                'Le déchiffrement des notifications est indisponible.',
                $exception->getMessage(),
            );
        }

        $this->assertSame($plaintext, DB::table('notifications')->where('id', $raw->id)->value('data'));

        DB::table('notifications')->where('id', $raw->id)->update(['data' => '']);
        $emptyNotification = $recipient->notifications()->firstOrFail();

        $this->expectException(NotificationCryptographicException::class);
        $emptyNotification->data;
    }
}
