<?php

namespace App\Shared\Audit\Backup;

use JsonException;

final class BackupKeyRing
{
    /**
     * @return array<string, string>
     */
    private function keyMap(string $mapConfigKey, string $singleConfigKey, string $activeKeyId): array
    {
        $map = $this->parseKeyMap($mapConfigKey);
        $single = config("audit.backup.{$singleConfigKey}");

        if (is_string($single) && trim($single) !== '') {
            $map[$activeKeyId] = $single;
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private function parseKeyMap(string $mapConfigKey): array
    {
        $rawMap = config("audit.backup.{$mapConfigKey}");

        if (! is_string($rawMap) || trim($rawMap) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawMap, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackupException("Configuration de clés {$mapConfigKey} invalide.");
        }

        if (! is_array($decoded)) {
            throw new BackupException("Configuration de clés {$mapConfigKey} invalide.");
        }

        $map = [];

        foreach ($decoded as $keyId => $value) {
            if (! is_string($keyId) || $keyId === '' || ! is_string($value)) {
                throw new BackupException("Configuration de clés {$mapConfigKey} invalide.");
            }

            $map[$keyId] = $value;
        }

        return $map;
    }

    public function activeMasterKeyId(): string
    {
        $keyId = config('audit.backup.master_key_id', 'v1');

        if (! is_string($keyId) || trim($keyId) === '') {
            throw new BackupException('Identifiant de clé maîtresse absent.');
        }

        return trim($keyId);
    }

    public function assertReady(): void
    {
        $masterKeyId = $this->activeMasterKeyId();
        $this->masterKey($masterKeyId);

        $signingKeyId = $this->activeSigningKeyId();
        $privateKey = $this->signingPrivateKey($signingKeyId);
        $publicKey = $this->signingPublicKey($signingKeyId);
        $derivedPublicKey = sodium_crypto_sign_publickey_from_secretkey($privateKey);

        if (! hash_equals($derivedPublicKey, $publicKey)) {
            throw new BackupException('Clé publique de signature incohérente avec la clé privée.');
        }
    }

    public function activeSigningKeyId(): string
    {
        $keyId = config('audit.backup.signing_key_id', 'v1');

        if (! is_string($keyId) || trim($keyId) === '') {
            throw new BackupException('Identifiant de clé de signature absent.');
        }

        return trim($keyId);
    }

    /**
     * @return non-empty-string
     */
    public function masterKey(string $keyId): string
    {
        $map = $this->keyMap('master_keys', 'master_key', $this->activeMasterKeyId());
        $encoded = $map[$keyId] ?? null;

        if ($encoded === null) {
            throw new BackupException("Clé maîtresse indisponible pour l’identifiant {$keyId}.");
        }

        return $this->decode($encoded, 32, 'clé maîtresse');
    }

    /**
     * @return non-empty-string
     */
    public function signingPrivateKey(?string $keyId = null): string
    {
        $map = $this->signingPrivateMap();
        $keyId = $keyId ?? $this->activeSigningKeyId();
        $encoded = $map[$keyId] ?? null;

        if ($encoded === null) {
            throw new BackupException("Clé privée de signature indisponible pour l’identifiant {$keyId}.");
        }

        return $this->decode($encoded, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'clé privée de signature');
    }

    /**
     * @return non-empty-string
     */
    public function signingPublicKey(string $keyId): string
    {
        $map = $this->signingPublicMap();
        $encoded = $map[$keyId] ?? null;

        if ($encoded !== null) {
            return $this->decode($encoded, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'clé publique de signature');
        }

        $privateMap = $this->signingPrivateMap();
        $privateEncoded = $privateMap[$keyId] ?? null;

        if ($privateEncoded !== null) {
            $private = $this->decode($privateEncoded, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'clé privée de signature');

            return sodium_crypto_sign_publickey_from_secretkey($private);
        }

        throw new BackupException("Clé publique de signature indisponible pour l’identifiant {$keyId}.");
    }

    /**
     * @return array<string, string>
     */
    private function signingPrivateMap(): array
    {
        return $this->keyMap(
            'signing_private_keys',
            'signing_private_key',
            $this->activeSigningKeyId(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function signingPublicMap(): array
    {
        return $this->keyMap(
            'signing_public_keys',
            'signing_public_key',
            $this->activeSigningKeyId(),
        );
    }

    /**
     * @return non-empty-string
     */
    private function decode(string $encoded, int $expectedBytes, string $label): string
    {
        $decoded = base64_decode(trim($encoded), true);

        if ($decoded === false || $decoded === '' || strlen($decoded) !== $expectedBytes) {
            throw new BackupException("Format invalide pour la {$label}.");
        }

        return $decoded;
    }
}
