<?php

namespace Tests\Support\Infrastructure;

use App\Shared\Notifications\Services\NotificationPayloadLoader;
use App\Shared\Notifications\Services\NotificationRegistry;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationNativePayloadMigrator;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Encryption\Encrypter;

trait TemporaryEncryptionKeys
{
    protected function configureTemporaryEncryption(string $currentByte = 'E', array $previousBytes = []): void
    {
        config()->set([
            'app.cipher' => 'AES-256-CBC',
            'app.key' => InfrastructureEnvironment::testAppKey($currentByte),
            'app.previous_keys' => array_map(
                static fn (string $byte): string => InfrastructureEnvironment::testAppKey($byte),
                $previousBytes,
            ),
        ]);
        $this->resetEncryptionServices();
    }

    /**
     * @param  list<string>  $previousKeys
     */
    protected function configureTemporaryEncryptionKeys(string $currentKey, array $previousKeys = []): void
    {
        config()->set([
            'app.cipher' => 'AES-256-CBC',
            'app.key' => $currentKey,
            'app.previous_keys' => $previousKeys,
        ]);
        $this->resetEncryptionServices();
    }

    protected function resetEncryptionServices(): void
    {
        foreach ([
            'encrypter',
            Encrypter::class,
            EncrypterContract::class,
            StringEncrypter::class,
            NotificationKeyRing::class,
            NotificationPayloadCipher::class,
            NotificationNativePayloadMigrator::class,
            NotificationRegistry::class,
            NotificationPayloadLoader::class,
        ] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
    }
}
