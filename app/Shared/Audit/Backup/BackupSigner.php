<?php

namespace App\Shared\Audit\Backup;

use JsonException;

final class BackupSigner
{
    public function __construct(
        private readonly BackupKeyRing $keys,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{key_id: string, signature: string}
     */
    public function sign(array $payload, ?string $keyId = null): array
    {
        $keyId = $keyId ?? $this->keys->activeSigningKeyId();
        $privateKey = $this->keys->signingPrivateKey($keyId);
        $payloadBytes = $this->canonicalJson($payload);
        $signature = sodium_crypto_sign_detached($payloadBytes, $privateKey);

        return [
            'key_id' => $keyId,
            'signature' => base64_encode($signature),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verify(array $payload, string $signature, string $keyId): void
    {
        $decoded = base64_decode(trim($signature), true);

        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new BackupException('Signature invalide.');
        }

        $publicKey = $this->keys->signingPublicKey($keyId);
        $payloadBytes = $this->canonicalJson($payload);

        if (! sodium_crypto_sign_verify_detached($decoded, $payloadBytes, $publicKey)) {
            throw new BackupException('Signature invalide.');
        }
    }

    public function canonicalJson(mixed $value): string
    {
        $normalized = $this->normalize($value);

        try {
            return json_encode(
                $normalized,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            throw new BackupException('Sérialisation canonique impossible.');
        }
    }

    private function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->normalize($item), $value);
        }

        ksort($value, SORT_STRING);

        foreach ($value as $key => $item) {
            $value[$key] = $this->normalize($item);
        }

        return $value;
    }
}
