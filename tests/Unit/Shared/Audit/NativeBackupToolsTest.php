<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\MysqlClientOptionFile;
use App\Shared\Audit\Backup\NativeDatabaseDumper;
use App\Shared\Audit\Backup\NativeDatabaseRestorer;
use App\Shared\Audit\Backup\ProcessRunner;
use Illuminate\Support\Str;
use Tests\TestCase;

class NativeBackupToolsTest extends TestCase
{
    public function test_dumper_and_restorer_refuse_unsupported_unauthorized_or_production_targets(): void
    {
        $dumper = new NativeDatabaseDumper;
        $this->assertThrowsBackup(fn () => $dumper->assertPrerequisites());

        $restorer = new NativeDatabaseRestorer;

        config()->set([
            'database.default' => 'sqlite',
            'audit.backup.restore_connection' => 'audit_restore',
            'database.connections.audit_restore_unknown' => null,
        ]);
        $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('sqlite'), 'non autorisée');

        config()->set('audit.backup.restore_connection', 'inconnue');
        $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('inconnue'), 'inconnue');

        config()->set([
            'database.connections.production_ref' => [
                'driver' => 'mysql',
                'host' => 'db.interne.test',
                'port' => '3306',
                'database' => 'rh_c2me',
                'username' => 'app',
                'password' => 'ne-pas-afficher',
                'unix_socket' => '',
            ],
            'database.connections.isolated_same' => [
                'driver' => 'mysql',
                'host' => 'db.interne.test',
                'port' => '3306',
                'database' => 'rh_c2me',
                'username' => 'restore',
                'password' => 'ne-pas-afficher',
                'unix_socket' => '',
            ],
            'database.connections.isolated_alias' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => '3306',
                'database' => 'rh_c2me',
                'username' => 'restore',
                'password' => '',
                'unix_socket' => '',
            ],
            'database.connections.isolated_symbolic' => [
                'driver' => 'mysql',
                'host' => 'db-restore.example.test',
                'port' => '3306',
                'database' => 'rh_c2me',
                'username' => 'restore',
                'password' => '',
                'unix_socket' => '',
            ],
            'database.connections.isolated_other_database' => [
                'driver' => 'mysql',
                'host' => 'db.interne.test',
                'port' => '3306',
                'database' => 'rh_c2me_restore',
                'username' => 'restore',
                'password' => '',
                'unix_socket' => '',
            ],
            'database.connections.isolated_url' => [
                'driver' => 'mysql',
                'url' => 'mysql://restore@db.interne.test/rh_c2me_restore',
                'host' => 'db.interne.test',
                'port' => '3306',
                'database' => 'rh_c2me_restore',
                'username' => 'restore',
                'password' => '',
                'unix_socket' => '',
            ],
            'database.connections.isolated_sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);
        config()->set('database.default', 'production_ref');

        try {
            config()->set('audit.backup.restore_connection', 'isolated_same');
            $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('isolated_same'), 'base de production');

            config()->set('database.connections.production_ref.host', 'localhost');
            config()->set('audit.backup.restore_connection', 'isolated_alias');
            $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('isolated_alias'), 'base de production');

            config()->set('database.connections.production_ref.host', 'db-prod.example.test');
            config()->set('audit.backup.restore_connection', 'isolated_symbolic');
            $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('isolated_symbolic'), 'hôtes symboliques');

            config()->set('audit.backup.restore_connection', 'isolated_other_database');
            $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('isolated_same'), 'non autorisée');

            config()->set('audit.backup.restore_connection', 'isolated_url');
            $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('isolated_url'), 'URL de connexion');

            config()->set('audit.backup.restore_connection', 'isolated_sqlite');
            $this->assertThrowsBackup(fn () => $restorer->assertTargetAvailable('isolated_sqlite'), 'MySQL ou MariaDB');

            config()->set('audit.backup.restore_connection', 'productions');
            $this->assertThrowsBackup(fn () => $restorer->assertRestoredAuditLog('production_ref'), 'non autorisée');
        } finally {
            config()->set('database.default', 'sqlite');
            config()->set('audit.backup.restore_connection', 'audit_restore');
        }
    }

    public function test_mysql_option_file_escapes_special_characters_and_has_private_permissions(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-mysql-'.Str::random(8).'.cnf';

        try {
            MysqlClientOptionFile::write($path, [
                'host' => 'localhost',
                'port' => '3306',
                'database' => 'rh',
                'username' => 'user',
                'password' => "p\"a\\ss\nword",
                'unix_socket' => '/run/mysqld.sock',
            ]);

            $content = file_get_contents($path);
            $this->assertIsString($content);
            $this->assertStringContainsString("password=\"p\\\"a\\\\ssword\"\n", $content);
            $this->assertStringContainsString("host=\"localhost\"\n", $content);
            $this->assertStringContainsString("socket=\"/run/mysqld.sock\"\n", $content);
            $this->assertStringContainsString("[client]\n", $content);
        } finally {
            @unlink($path);
        }
    }

    public function test_process_runner_streams_stdin_and_stdout_without_shell_injection(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-process-'.Str::random(10);

        try {
            mkdir($directory, 0700, true);
            $stdin = $directory.'/in.txt';
            $stdout = $directory.'/out.txt';
            file_put_contents($stdin, 'entrée;avec|caractères');

            $runner = new ProcessRunner;
            $result = $runner->run(
                [
                    PHP_BINARY,
                    '-r',
                    'fwrite(STDOUT, stream_get_contents(STDIN)); fwrite(STDERR, "message-erreur");',
                ],
                $stdin,
                $stdout,
            );

            $this->assertSame(0, $result['exit_code']);
            $this->assertStringContainsString('message-erreur', $result['stderr']);
            $this->assertSame('entrée;avec|caractères', file_get_contents($stdout));

            $failed = $runner->run(
                [PHP_BINARY, '-r', 'fwrite(STDERR, "échec"); exit(3);'],
                null,
                $directory.'/failed.txt',
            );
            $this->assertSame(3, $failed['exit_code']);
            $this->assertStringContainsString('échec', $failed['stderr']);
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }

    private function assertThrowsBackup(callable $callback, ?string $messagePart = null): void
    {
        try {
            $callback();
        } catch (BackupException $exception) {
            $this->addToAssertionCount(1);

            if ($messagePart !== null) {
                $this->assertStringContainsString($messagePart, $exception->getMessage());
            }

            return;
        }

        $this->fail('Une BackupException était attendue.');
    }
}
