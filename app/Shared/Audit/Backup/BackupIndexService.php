<?php

namespace App\Shared\Audit\Backup;

final class BackupIndexService
{
    public const string SCHEMA = 'c2me-audit-backup-index/v1';

    public const int MAX_ENTRIES = 10_000;

    public function __construct(
        private readonly BackupSignedDocument $documents,
        private readonly BackupObjectLayout $layout,
    ) {}

    /**
     * @return array{
     *     schema: string,
     *     environment: string,
     *     updated_at_utc: string,
     *     entries: list<array<string, mixed>>
     * }
     */
    public function emptyPayload(string $updatedAtUtc): array
    {
        BackupObjectLayout::parseTimestamp($updatedAtUtc);

        return [
            'schema' => self::SCHEMA,
            'environment' => $this->layout->environment(),
            'updated_at_utc' => $updatedAtUtc,
            'entries' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public function append(array $payload, array $entry, string $updatedAtUtc): array
    {
        $this->validate($payload);
        $this->validateEntry($entry);
        BackupObjectLayout::parseTimestamp($updatedAtUtc);

        if ($payload['environment'] !== $this->layout->environment()) {
            throw new BackupException('Index de sauvegardes d’un autre environnement.');
        }

        $entries = $payload['entries'];

        foreach ($entries as $existing) {
            if ($existing['backup_id'] === $entry['backup_id']) {
                throw new BackupException('Sauvegarde déjà référencée dans l’index.');
            }
        }

        $entries[] = $entry;

        usort(
            $entries,
            static fn (array $left, array $right): int => strcmp(
                (string) $left['created_at_utc'],
                (string) $right['created_at_utc'],
            ) ?: strcmp((string) $left['backup_id'], (string) $right['backup_id']),
        );

        if (count($entries) > self::MAX_ENTRIES) {
            throw new BackupException('Index de sauvegardes saturé.');
        }

        $updated = [
            'schema' => self::SCHEMA,
            'environment' => $this->layout->environment(),
            'updated_at_utc' => $updatedAtUtc,
            'entries' => $entries,
        ];

        $this->validate($updated);

        return $updated;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function encode(array $payload): string
    {
        $this->validate($payload);

        return $this->documents->encode($payload);
    }

    /**
     * @return array{
     *     schema: string,
     *     environment: string,
     *     updated_at_utc: string,
     *     entries: list<array<string, mixed>>
     * }
     */
    public function decode(string $raw): array
    {
        $payload = $this->documents->decode($raw);
        $this->validate($payload);

        return [
            'schema' => self::SCHEMA,
            'environment' => (string) $payload['environment'],
            'updated_at_utc' => (string) $payload['updated_at_utc'],
            'entries' => $this->normalizeEntries($payload['entries']),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeEntries(mixed $entries): array
    {
        if (! is_array($entries)) {
            throw new BackupException('Index de sauvegardes invalide.');
        }

        $normalized = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                throw new BackupException('Entrée d’index invalide.');
            }

            $item = [];

            foreach ($entry as $key => $value) {
                if (! is_string($key)) {
                    throw new BackupException('Entrée d’index invalide.');
                }

                $item[$key] = $value;
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function validate(array $payload): void
    {
        if (
            ($payload['schema'] ?? null) !== self::SCHEMA
            || ! is_string($payload['environment'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $payload['environment']) !== 1
            || ! is_string($payload['updated_at_utc'] ?? null)
            || ! is_array($payload['entries'] ?? null)
            || ! array_is_list($payload['entries'])
            || count($payload['entries']) > self::MAX_ENTRIES
        ) {
            throw new BackupException('Index de sauvegardes invalide.');
        }

        BackupObjectLayout::parseTimestamp($payload['updated_at_utc']);

        if ($payload['environment'] !== $this->layout->environment()) {
            throw new BackupException('Index de sauvegardes d’un autre environnement.');
        }

        $seen = [];
        $previous = null;

        foreach ($payload['entries'] as $entry) {
            $this->validateEntry($entry);

            if (($entry['environment'] ?? null) !== $payload['environment']) {
                throw new BackupException('Sauvegarde d’un autre environnement dans l’index.');
            }

            $id = (string) $entry['backup_id'];

            if (isset($seen[$id])) {
                throw new BackupException('Sauvegarde dupliquée dans l’index.');
            }

            $seen[$id] = true;
            $sortKey = $entry['created_at_utc'].'|'.$id;

            if ($previous !== null && strcmp($previous, $sortKey) >= 0) {
                throw new BackupException('Index de sauvegardes non trié.');
            }

            $previous = $sortKey;
        }
    }

    /**
     * @param  array<string, mixed>  $receipt
     * @return array<string, mixed>
     */
    public function entryFromReceipt(
        array $receipt,
        string $receiptKey,
        string $receiptSha256,
        string $receiptVersionId,
    ): array {
        $archive = $receipt['archive'] ?? null;
        $encryption = $receipt['encryption'] ?? null;

        if (! is_array($archive) || ! is_array($encryption)) {
            throw new BackupException('Reçu incomplet pour l’index.');
        }

        $entry = [
            'backup_id' => strtolower((string) $receipt['backup_id']),
            'environment' => (string) $receipt['environment'],
            'created_at_utc' => (string) $receipt['created_at_utc'],
            'completed_at_utc' => (string) $receipt['completed_at_utc'],
            'object_key' => (string) $archive['object_key'],
            'object_version_id' => (string) $archive['s3_version_id'],
            'ciphertext_size' => (int) $archive['ciphertext_size'],
            'ciphertext_sha256' => strtolower((string) $archive['ciphertext_sha256']),
            'manifest_sha256' => strtolower((string) $receipt['manifest_sha256']),
            'plaintext_size' => (int) $encryption['plaintext_size'],
            'files_count' => (int) $receipt['files_count'],
            'receipt_key' => $receiptKey,
            'receipt_sha256' => $receiptSha256,
            'receipt_version_id' => $receiptVersionId,
        ];

        $this->validateEntry($entry);

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function validateEntry(array $entry): void
    {
        $required = [
            'backup_id',
            'environment',
            'created_at_utc',
            'completed_at_utc',
            'object_key',
            'object_version_id',
            'ciphertext_size',
            'ciphertext_sha256',
            'manifest_sha256',
            'plaintext_size',
            'files_count',
            'receipt_key',
            'receipt_sha256',
            'receipt_version_id',
        ];

        foreach ($required as $key) {
            if (! array_key_exists($key, $entry)) {
                throw new BackupException('Entrée d’index incomplète.');
            }
        }

        if (
            ! is_string($entry['backup_id'] ?? null)
            || ! BackupObjectLayout::isValidBackupId($entry['backup_id'])
            || ! is_string($entry['environment'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $entry['environment']) !== 1
            || ! is_string($entry['created_at_utc'] ?? null)
            || ! is_string($entry['completed_at_utc'] ?? null)
            || ! is_string($entry['object_key'] ?? null)
            || ! is_string($entry['object_version_id'] ?? null)
            || trim($entry['object_version_id']) === ''
            || strlen($entry['object_version_id']) > 1024
            || ! is_int($entry['ciphertext_size'] ?? null)
            || $entry['ciphertext_size'] < 1
            || ! is_string($entry['ciphertext_sha256'] ?? null)
            || ! BackupManifestService::isSha256($entry['ciphertext_sha256'])
            || ! is_string($entry['manifest_sha256'] ?? null)
            || ! BackupManifestService::isSha256($entry['manifest_sha256'])
            || ! is_int($entry['plaintext_size'] ?? null)
            || $entry['plaintext_size'] < 0
            || $entry['plaintext_size'] > BackupCipher::MAX_PLAINTEXT_BYTES
            || ! is_int($entry['files_count'] ?? null)
            || $entry['files_count'] < 0
            || ! is_string($entry['receipt_key'] ?? null)
            || ! is_string($entry['receipt_sha256'] ?? null)
            || ! BackupManifestService::isSha256($entry['receipt_sha256'])
            || ! is_string($entry['receipt_version_id'] ?? null)
            || trim($entry['receipt_version_id']) === ''
            || strlen($entry['receipt_version_id']) > 1024
        ) {
            throw new BackupException('Entrée d’index invalide.');
        }

        $backupId = strtolower($entry['backup_id']);
        $createdAt = BackupObjectLayout::parseTimestamp($entry['created_at_utc']);
        $completedAt = BackupObjectLayout::parseTimestamp($entry['completed_at_utc']);

        if ($completedAt->lessThan($createdAt)) {
            throw new BackupException('Dates d’une entrée d’index incohérentes.');
        }

        $expectedObjectKey = sprintf(
            'backups/%s/%s/%s/%s/archive.c2me',
            $entry['environment'],
            $createdAt->format('Y'),
            $createdAt->format('m'),
            $backupId,
        );

        if ($entry['object_key'] !== $expectedObjectKey) {
            throw new BackupException('Clé d’objet incohérente dans l’index.');
        }

        $expectedReceiptKey = sprintf(
            'backups/%s/%s/%s/%s/receipt.json',
            $entry['environment'],
            $createdAt->format('Y'),
            $createdAt->format('m'),
            $backupId,
        );

        if ($entry['receipt_key'] !== $expectedReceiptKey) {
            throw new BackupException('Clé de reçu incohérente dans l’index.');
        }
    }
}
