<?php

namespace App\Shared\Audit\Backup;

use App\Shared\Audit\Contracts\BackupDatabaseRestorer;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;

final class NativeDatabaseRestorer implements BackupDatabaseRestorer
{
    public function __construct(
        private readonly ProcessRunner $runner = new ProcessRunner,
    ) {}

    public function assertTargetAvailable(string $connectionName): array
    {
        $config = $this->assertNotProductionTarget($connectionName);
        $driver = (string) ($config['driver'] ?? '');
        $database = trim((string) ($config['database'] ?? ''));

        $this->findBinary($this->binary($driver));

        try {
            $connection = DB::connection($connectionName);
            $connection->getPdo();
            $tables = $connection->select(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() LIMIT 1',
            );

            if ($tables !== []) {
                throw new BackupException('Restauration refusée : la base cible contient déjà des tables.');
            }

            $versionRow = $connection->selectOne('SELECT VERSION() AS version');
            $serverVersion = (string) ($versionRow->version ?? 'unknown');
        } catch (BackupException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new BackupException('Connexion à la base isolée impossible.', 0, $exception);
        }

        return [
            'connection' => $connectionName,
            'driver' => $driver,
            'database' => $database,
            'server_version' => $serverVersion,
        ];
    }

    public function restore(string $sqlPath, string $connectionName): void
    {
        $this->assertTargetAvailable($connectionName);
        $config = $this->assertNotProductionTarget($connectionName);
        $driver = (string) ($config['driver'] ?? '');
        $database = trim((string) ($config['database'] ?? ''));

        $binaryPath = $this->findBinary($this->binary($driver));
        $optionFile = dirname($sqlPath).'/.mysql-restore-'.bin2hex(random_bytes(8)).'.cnf';
        MysqlClientOptionFile::write($optionFile, $config);

        try {
            $result = $this->runner->run([
                $binaryPath,
                '--defaults-extra-file='.$optionFile,
                '--default-character-set=utf8mb4',
                $database,
            ], $sqlPath);
        } finally {
            @unlink($optionFile);
        }

        if ($result['exit_code'] !== 0) {
            throw new BackupException('Échec de l’import SQL isolé (code '.$result['exit_code'].').');
        }
    }

    public function assertRestoredAuditLog(string $connectionName): void
    {
        $this->assertNotProductionTarget($connectionName);

        try {
            DB::connection($connectionName)->selectOne('SELECT 1 AS present FROM activity_log LIMIT 1');
        } catch (\Throwable $exception) {
            throw new BackupException('Table activity_log absente ou illisible après restauration.', 0, $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function assertNotProductionTarget(string $connectionName): array
    {
        $connectionName = trim($connectionName);
        $authorizedConnection = $this->authorizedConnectionName();

        if ($connectionName === '' || $connectionName !== $authorizedConnection) {
            throw new BackupException(
                "Connexion de restauration non autorisée : seule la connexion {$authorizedConnection} configurée dans audit.backup.restore_connection est acceptée.",
            );
        }

        if ($connectionName === DB::getDefaultConnection()) {
            throw new BackupException('La connexion cible de restauration doit être distincte de la connexion applicative.');
        }

        $config = config("database.connections.{$connectionName}");

        if (! is_array($config)) {
            throw new BackupException('Connexion de restauration inconnue.');
        }

        if (! in_array((string) ($config['driver'] ?? ''), ['mysql', 'mariadb'], true)) {
            throw new BackupException('La cible de restauration doit être MySQL ou MariaDB.');
        }

        $target = $this->normalizeTargetConfiguration($config, 'cible de restauration');

        $productionName = DB::getDefaultConnection();
        $productionConfig = config("database.connections.{$productionName}");

        if (is_array($productionConfig) && in_array((string) ($productionConfig['driver'] ?? ''), ['mysql', 'mariadb'], true)) {
            $production = $this->normalizeTargetConfiguration($productionConfig, 'connexion de production');
            $this->assertTargetIsNotProduction($target, $production);
        }

        return $config;
    }

    private function authorizedConnectionName(): string
    {
        $configured = config('audit.backup.restore_connection', 'audit_restore');

        if (! is_string($configured) || trim($configured) === '') {
            throw new BackupException('Connexion de restauration autorisée non configurée.');
        }

        return trim($configured);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{driver: string, host: string, host_key: string, port: int, database: string, socket: string}
     */
    private function normalizeTargetConfiguration(array $config, string $label): array
    {
        $url = $config['url'] ?? null;

        if (is_string($url) && trim($url) !== '') {
            throw new BackupException("Configuration ambiguë pour la {$label} : URL de connexion non prise en charge.");
        }

        $driver = (string) ($config['driver'] ?? '');
        $database = trim((string) ($config['database'] ?? ''));
        $socket = trim((string) ($config['unix_socket'] ?? ''));
        $host = trim((string) ($config['host'] ?? ''));

        if ($database === '' || preg_match('/[\x00-\x1F\x7F]/', $database) === 1) {
            throw new BackupException("Configuration ambiguë pour la {$label} : base de données absente ou invalide.");
        }

        if ($socket !== '' && (str_contains($socket, "\0") || preg_match('/[\x00-\x1F\x7F]/', $socket) === 1)) {
            throw new BackupException("Configuration ambiguë pour la {$label} : socket invalide.");
        }

        if ($socket === '' && $host === '') {
            throw new BackupException("Configuration incomplète pour la {$label} : hôte ou socket requis.");
        }

        if (
            $host !== ''
            && (
                preg_match('/[\x00-\x1F\x7F]/', $host) === 1
                || str_contains($host, '://')
                || str_contains($host, '/')
                || str_contains($host, '\\')
                || preg_match('/\s/', $host) === 1
            )
        ) {
            throw new BackupException("Configuration ambiguë pour la {$label} : hôte invalide.");
        }

        $port = $this->normalizePort($config['port'] ?? '');

        if ($port === null) {
            throw new BackupException("Configuration ambiguë pour la {$label} : port invalide.");
        }

        return [
            'driver' => $driver,
            'host' => $host,
            'host_key' => $this->normalizeHost($host),
            'port' => $port,
            'database' => $database,
            'socket' => $socket === '' ? '' : $this->canonicalSocket($socket),
        ];
    }

    /**
     * @param  array{driver: string, host: string, host_key: string, port: int, database: string, socket: string}  $target
     * @param  array{driver: string, host: string, host_key: string, port: int, database: string, socket: string}  $production
     */
    private function assertTargetIsNotProduction(array $target, array $production): void
    {
        if (strcasecmp($target['database'], $production['database']) !== 0) {
            return;
        }

        if ($target['socket'] !== '' || $production['socket'] !== '') {
            if ($target['socket'] !== '' && $production['socket'] !== '') {
                if ($target['socket'] === $production['socket']) {
                    throw new BackupException('Restauration refusée : la cible correspond à la base de production.');
                }

                return;
            }

            throw new BackupException('Restauration refusée : configuration ambiguë entre socket et hôte pour la même base.');
        }

        if ($target['host_key'] === $production['host_key']) {
            if ($target['port'] === $production['port']) {
                throw new BackupException('Restauration refusée : la cible correspond à la base de production.');
            }

            throw new BackupException('Restauration refusée : même hôte que la production pour la même base, ports différents ambigus.');
        }

        if (
            str_starts_with($target['host_key'], 'host:')
            || str_starts_with($production['host_key'], 'host:')
        ) {
            throw new BackupException('Restauration refusée : hôtes symboliques distincts non vérifiables pour la même base.');
        }
    }

    private function normalizePort(mixed $port): ?int
    {
        if (is_int($port)) {
            return $port >= 1 && $port <= 65535 ? $port : null;
        }

        if (is_string($port) && ctype_digit(trim($port))) {
            $value = (int) trim($port);

            return $value >= 1 && $value <= 65535 ? $value : null;
        }

        return null;
    }

    private function normalizeHost(string $host): string
    {
        $normalized = strtolower(rtrim(trim($host), '.'));

        if ($normalized === 'localhost' || $normalized === '127.0.0.1' || $normalized === '::1' || $normalized === '[::1]') {
            return 'loopback';
        }

        $candidate = trim($normalized, '[]');
        $packed = @inet_pton($candidate);

        if ($packed !== false) {
            return 'ip:'.bin2hex($packed);
        }

        return 'host:'.$normalized;
    }

    private function canonicalSocket(string $socket): string
    {
        $real = realpath($socket);

        if ($real !== false) {
            return str_replace('\\', '/', $real);
        }

        return rtrim(str_replace('\\', '/', trim($socket)), '/');
    }

    private function binary(string $driver): string
    {
        return $driver === 'mariadb' ? 'mariadb' : 'mysql';
    }

    private function findBinary(string $binary): string
    {
        $configured = config('audit.backup.restore_binary');

        if (is_string($configured) && trim($configured) !== '') {
            $binary = trim($configured);
        }

        if (is_file($binary) && is_executable($binary)) {
            return $binary;
        }

        $found = (new ExecutableFinder)->find($binary);

        if ($found === null) {
            throw new BackupException("Client SQL introuvable : {$binary}.");
        }

        return $found;
    }
}
