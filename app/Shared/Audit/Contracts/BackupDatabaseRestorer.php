<?php

namespace App\Shared\Audit\Contracts;

interface BackupDatabaseRestorer
{
    /**
     * @return array{connection: string, driver: string, database: string, server_version: string}
     */
    public function assertTargetAvailable(string $connectionName): array;

    public function restore(string $sqlPath, string $connectionName): void;

    public function assertRestoredAuditLog(string $connectionName): void;
}
