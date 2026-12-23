<?php

namespace App\Shared\Audit\Data;

final readonly class AuditBackupRestoreResult
{
    public function __construct(
        public string $backupId,
        public string $connection,
        public string $database,
        public string $filesDirectory,
        public int $filesCount,
        public string $manifestSha256,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'backup_id' => $this->backupId,
            'connection' => $this->connection,
            'database' => $this->database,
            'files_directory' => $this->filesDirectory,
            'files_count' => $this->filesCount,
            'manifest_sha256' => $this->manifestSha256,
        ];
    }
}
