<?php

namespace App\Shared\Audit\Contracts;

interface BackupDatabaseDumper
{
    public function assertPrerequisites(): void;

    /**
     * @return array{
     *     driver: string,
     *     server_version: string,
     *     database: string,
     *     dump_size: int,
     *     dump_sha256: string
     * }
     */
    public function dump(string $outputPath): array;
}
