<?php

namespace Tests\Fixtures\Audit\Backup;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Contracts\BackupDatabaseRestorer;

final class FakeBackupDatabaseRestorer implements BackupDatabaseRestorer
{
    /**
     * @var array<string, array{connection: string, driver: string, database: string, server_version: string}>
     */
    public array $targets = [
        'audit_restore' => [
            'connection' => 'audit_restore',
            'driver' => 'mysql',
            'database' => 'rh_c2me_restore_test',
            'server_version' => '8.4.0-test',
        ],
        'other_empty' => [
            'connection' => 'other_empty',
            'driver' => 'mysql',
            'database' => 'rh_c2me_other_empty',
            'server_version' => '8.4.0-test',
        ],
    ];

    public ?string $failAssertTarget = null;

    public ?string $failRestore = null;

    public ?string $failAuditLog = null;

    public bool $auditLogPresent = true;

    /** @var list<array{connection: string, path: string, sql: string}> */
    public array $restored = [];

    public int $auditLogChecks = 0;

    public function assertTargetAvailable(string $connectionName): array
    {
        if ($this->failAssertTarget !== null) {
            throw new BackupException($this->failAssertTarget);
        }

        if (! isset($this->targets[$connectionName])) {
            throw new BackupException('Connexion de restauration inconnue.');
        }

        return $this->targets[$connectionName];
    }

    public function restore(string $sqlPath, string $connectionName): void
    {
        $this->assertTargetAvailable($connectionName);

        if ($this->failRestore !== null) {
            throw new BackupException($this->failRestore);
        }

        $sql = file_get_contents($sqlPath);

        if ($sql === false) {
            throw new BackupException('Dump SQL de test illisible.');
        }

        $this->restored[] = [
            'connection' => $connectionName,
            'path' => $sqlPath,
            'sql' => $sql,
        ];
    }

    public function assertRestoredAuditLog(string $connectionName): void
    {
        $this->auditLogChecks++;
        $this->assertTargetAvailable($connectionName);

        if ($this->failAuditLog !== null) {
            throw new BackupException($this->failAuditLog);
        }

        if (! $this->auditLogPresent) {
            throw new BackupException('Table activity_log absente ou illisible après restauration.');
        }
    }
}
