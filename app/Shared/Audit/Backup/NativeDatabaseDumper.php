<?php

namespace App\Shared\Audit\Backup;

use App\Shared\Audit\Contracts\BackupDatabaseDumper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;

final class NativeDatabaseDumper implements BackupDatabaseDumper
{
    public function __construct(
        private readonly ProcessRunner $runner = new ProcessRunner,
    ) {}

    public function assertPrerequisites(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new BackupException('Moteur de base de données non pris en charge pour la sauvegarde native.');
        }

        $binary = $this->binary($driver);
        $this->findBinary($binary);

        if (! Schema::connection($connection->getName())->hasTable('activity_log')) {
            throw new BackupException('Table activity_log absente.');
        }

        try {
            $rows = DB::select(
                'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES '
                ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'",
            );
        } catch (\Throwable $exception) {
            throw new BackupException('Vérification des moteurs de tables impossible.', 0, $exception);
        }

        if ($rows === []) {
            throw new BackupException('Aucune table métier à sauvegarder.');
        }

        foreach ($rows as $row) {
            $engine = (string) ($row->ENGINE ?? '');

            if (strcasecmp($engine, 'InnoDB') !== 0) {
                throw new BackupException('Une table non transactionnelle InnoDB empêche la sauvegarde cohérente.');
            }
        }
    }

    public function dump(string $outputPath): array
    {
        $this->assertPrerequisites();

        $connectionName = DB::getDefaultConnection();
        $connectionConfig = config("database.connections.{$connectionName}");

        if (! is_array($connectionConfig)) {
            throw new BackupException('Configuration de la connexion base de données absente.');
        }

        $driver = (string) ($connectionConfig['driver'] ?? 'mysql');
        $binary = $this->binary($driver);
        $binaryPath = $this->findBinary($binary);
        $optionFile = dirname($outputPath).'/.mysql-'.bin2hex(random_bytes(8)).'.cnf';
        MysqlClientOptionFile::write($optionFile, $connectionConfig);

        $database = (string) ($connectionConfig['database'] ?? '');

        if ($database === '') {
            @unlink($optionFile);

            throw new BackupException('Nom de base de données absent pour le dump.');
        }

        $command = [
            $binaryPath,
            '--defaults-extra-file='.$optionFile,
            '--single-transaction',
            '--quick',
            '--routines',
            '--events',
            '--triggers',
            '--no-tablespaces',
        ];

        if ($driver === 'mysql') {
            $command[] = '--set-gtid-purged=OFF';
        }

        $command[] = '--hex-blob';
        $command[] = '--default-character-set=utf8mb4';
        $command[] = $database;

        try {
            $result = $this->runner->run($command, null, $outputPath);
        } finally {
            @unlink($optionFile);
        }

        if ($result['exit_code'] !== 0) {
            throw new BackupException('Échec du dump SQL (code '.$result['exit_code'].').');
        }

        $size = filesize($outputPath);
        $hash = hash_file('sha256', $outputPath);

        if ($size === false || $hash === false || $size < 1) {
            throw new BackupException('Dump SQL vide ou illisible.');
        }

        try {
            $versionRow = DB::selectOne('SELECT VERSION() AS version');
            $serverVersion = (string) ($versionRow->version ?? 'unknown');
        } catch (\Throwable) {
            $serverVersion = 'unknown';
        }

        return [
            'driver' => $driver,
            'server_version' => $serverVersion,
            'database' => $database,
            'dump_size' => $size,
            'dump_sha256' => $hash,
        ];
    }

    private function binary(string $driver): string
    {
        return $driver === 'mariadb' ? 'mariadb-dump' : 'mysqldump';
    }

    private function findBinary(string $binary): string
    {
        $configured = config('audit.backup.dump_binary');

        if (is_string($configured) && trim($configured) !== '') {
            $binary = trim($configured);
        }

        if (is_file($binary) && is_executable($binary)) {
            return $binary;
        }

        $found = (new ExecutableFinder)->find($binary);

        if ($found === null) {
            throw new BackupException("Outil de dump introuvable : {$binary}.");
        }

        return $found;
    }
}
