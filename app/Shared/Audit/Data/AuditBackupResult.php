<?php

namespace App\Shared\Audit\Data;

final readonly class AuditBackupResult
{
    public function __construct(
        public string $backupId,
        public string $environment,
        public string $state,
        public string $createdAtUtc,
        public string $completedAtUtc,
        public string $objectKey,
        public string $objectVersionId,
        public string $ciphertextSha256,
        public int $ciphertextSize,
        public string $manifestSha256,
        public int $plaintextSize,
        public int $filesCount,
        public string $databaseDriver,
        public string $databaseName,
        public string $receiptKey,
        public string $receiptSha256,
        public string $receiptVersionId,
        public string $indexKey,
        public string $indexVersionId,
        /** @var list<string> */
        public array $coherenceLimits = [],
    ) {}

    /**
     * @return array<string, int|string|list<string>>
     */
    public function toArray(): array
    {
        return [
            'backup_id' => $this->backupId,
            'environment' => $this->environment,
            'state' => $this->state,
            'created_at_utc' => $this->createdAtUtc,
            'completed_at_utc' => $this->completedAtUtc,
            'object_key' => $this->objectKey,
            'object_version_id' => $this->objectVersionId,
            'ciphertext_sha256' => $this->ciphertextSha256,
            'ciphertext_size' => $this->ciphertextSize,
            'manifest_sha256' => $this->manifestSha256,
            'plaintext_size' => $this->plaintextSize,
            'files_count' => $this->filesCount,
            'database_driver' => $this->databaseDriver,
            'database_name' => $this->databaseName,
            'receipt_key' => $this->receiptKey,
            'receipt_sha256' => $this->receiptSha256,
            'receipt_version_id' => $this->receiptVersionId,
            'index_key' => $this->indexKey,
            'index_version_id' => $this->indexVersionId,
            'coherence_limits' => $this->coherenceLimits,
        ];
    }
}
