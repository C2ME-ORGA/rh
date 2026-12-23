<?php

namespace App\Shared\Audit\Backup;

use JsonException;

final class BackupSignedDocument
{
    public const string FORMAT = 'c2me-audit-backup-signed/v1';

    public const int MAX_BYTES = 16_777_216;

    public function __construct(
        private readonly BackupSigner $signer,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function encode(array $payload, ?string $keyId = null): string
    {
        $signature = $this->signer->sign($payload, $keyId);

        return $this->signer->canonicalJson([
            'format' => self::FORMAT,
            'payload' => $payload,
            'key_id' => $signature['key_id'],
            'signature' => $signature['signature'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function decode(string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES || preg_match('//u', $raw) !== 1) {
            throw new BackupException('Document signé invalide.');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackupException('Document signé illisible.');
        }

        if (! is_array($decoded) || count($decoded) !== 4) {
            throw new BackupException('Structure du document signé invalide.');
        }

        foreach (['format', 'payload', 'key_id', 'signature'] as $key) {
            if (! array_key_exists($key, $decoded)) {
                throw new BackupException('Structure du document signé invalide.');
            }
        }

        if (
            $decoded['format'] !== self::FORMAT
            || ! is_array($decoded['payload'])
            || ! is_string($decoded['key_id'])
            || trim($decoded['key_id']) === ''
            || strlen($decoded['key_id']) > 128
            || ! is_string($decoded['signature'])
        ) {
            throw new BackupException('Structure du document signé invalide.');
        }

        if (! hash_equals($this->signer->canonicalJson($decoded), $raw)) {
            throw new BackupException('Document signé non canonique.');
        }

        $this->signer->verify($decoded['payload'], $decoded['signature'], $decoded['key_id']);

        /** @var array<string, mixed> $payload */
        $payload = $decoded['payload'];

        return $payload;
    }
}
