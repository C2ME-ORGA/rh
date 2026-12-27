<?php

namespace App\Shared\Audit\Backup;

final class MysqlClientOptionFile
{
    /**
     * @param  array<string, mixed>  $connection
     */
    public static function write(string $path, array $connection): void
    {
        $host = (string) ($connection['host'] ?? '127.0.0.1');
        $port = (string) ($connection['port'] ?? '3306');
        $database = (string) ($connection['database'] ?? '');
        $username = (string) ($connection['username'] ?? '');
        $password = (string) ($connection['password'] ?? '');
        $socket = (string) ($connection['unix_socket'] ?? '');

        $lines = [
            '[client]',
            'host='.self::quote($host),
            'port='.self::quote($port),
            'user='.self::quote($username),
            'password='.self::quote($password),
        ];

        if ($socket !== '') {
            $lines[] = 'socket='.self::quote($socket);
        }

        $content = implode("\n", $lines)."\n";

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new BackupException('Création du fichier de configuration SQL temporaire impossible.');
        }

        @chmod($path, 0600);
    }

    private static function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value).'"';
    }
}
