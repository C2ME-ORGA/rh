<?php

namespace Tests\Fixtures\Audit\Backup;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Contracts\BackupDatabaseDumper;

final class FakeBackupDatabaseDumper implements BackupDatabaseDumper
{
    public int $prerequisiteCalls = 0;

    public int $dumpCalls = 0;

    public bool $failPrerequisites = false;

    public bool $failDump = false;

    public string $sql = "-- Dump SQL de test\nCREATE TABLE activity_log (id INT);\nINSERT INTO activity_log VALUES (1);\n";

    public string $driver = 'mysql';

    public string $serverVersion = '8.4.0-test';

    public string $database = 'rh_c2me_test';

    public function assertPrerequisites(): void
    {
        $this->prerequisiteCalls++;

        if ($this->failPrerequisites) {
            throw new BackupException('Prérequis de dump simulés en échec.');
        }
    }

    public function dump(string $outputPath): array
    {
        $this->dumpCalls++;

        if ($this->failDump) {
            throw new BackupException('Dump SQL simulé en échec.');
        }

        if (file_put_contents($outputPath, $this->sql) === false) {
            throw new BackupException('Écriture du dump de test impossible.');
        }

        return [
            'driver' => $this->driver,
            'server_version' => $this->serverVersion,
            'database' => $this->database,
            'dump_size' => strlen($this->sql),
            'dump_sha256' => hash('sha256', $this->sql),
        ];
    }
}
