<?php

namespace App\Shared\Audit\Data;

final readonly class AuditVerifiedBackup
{
    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        public string $backupId,
        public string $environment,
        public string $createdAtUtc,
        public string $completedAtUtc,
        public string $objectKey,
        public string $objectVersionId,
        public string $receiptKey,
        public string $receiptSha256,
        public int $ciphertextSize,
        public string $ciphertextSha256,
        public string $manifestSha256,
        public int $plaintextSize,
        public int $filesCount,
        public string $databaseDriver,
        public string $databaseName,
        public string $databaseServerVersion,
        public array $manifest,
        public string $archivePath,
        public string $workingDirectory,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'backup_id' => $this->backupId,
            'environment' => $this->environment,
            'created_at_utc' => $this->createdAtUtc,
            'completed_at_utc' => $this->completedAtUtc,
            'object_key' => $this->objectKey,
            'object_version_id' => $this->objectVersionId,
            'receipt_key' => $this->receiptKey,
            'receipt_sha256' => $this->receiptSha256,
            'ciphertext_size' => $this->ciphertextSize,
            'ciphertext_sha256' => $this->ciphertextSha256,
            'manifest_sha256' => $this->manifestSha256,
            'plaintext_size' => $this->plaintextSize,
            'files_count' => $this->filesCount,
            'database_driver' => $this->databaseDriver,
            'database_name' => $this->databaseName,
            'database_server_version' => $this->databaseServerVersion,
        ];
    }
}
