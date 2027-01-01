<?php

namespace Tests\Unit\Support\Process;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\Process\ProtectedProcessInput;
use Tests\Support\Process\WindowsFileAcl;

final class ProtectedProcessInputTest extends TestCase
{
    public function test_payload_is_created_in_private_temporary_location_and_consumed(): void
    {
        $payload = ['secret' => 'super-secret-value', 'nested' => ['a' => 1, 'b' => 'valeur']];
        $input = ProtectedProcessInput::create($payload);

        $path = $input->path();
        $directory = $input->directory();

        try {
            $this->assertFileExists($path);
            $this->assertDirectoryExists($directory);
            $this->assertStringStartsWith(
                strtolower((string) realpath(sys_get_temp_dir())),
                strtolower((string) realpath($path)),
            );
            $this->assertStringNotContainsString(
                strtolower((string) realpath($this->projectRoot())),
                strtolower((string) realpath($path)),
            );
            $this->assertStringNotContainsString('super-secret-value', basename($path));

            if (DIRECTORY_SEPARATOR !== '\\') {
                $this->assertSame(0600, fileperms($path) & 0777);
                $this->assertSame(0700, fileperms($directory) & 0777);
            } else {
                $this->assertRestrictiveWindowsAcl($directory, true);
                $this->assertRestrictiveWindowsAcl($path, false);
            }

            $this->assertSame($payload, ProtectedProcessInput::readAndConsume($path));
            $this->assertFileDoesNotExist($path);
            $this->assertDirectoryDoesNotExist($directory);
        } finally {
            $input->cleanup();
        }

        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function test_child_process_reads_payload_without_secret_in_argv(): void
    {
        $secret = 'child-secret-9381';
        $input = ProtectedProcessInput::create([
            'secret' => $secret,
            'other' => 'valeur',
        ]);
        $path = $input->path();

        try {
            $code = 'require '.var_export($this->projectRoot().'/vendor/autoload.php', true).';'
                .'$payload = Tests\\Support\\Process\\ProtectedProcessInput::readAndConsume((string) ($argv[1] ?? ""));'
                .'echo hash("sha256", (string) ($payload["secret"] ?? ""));';
            $command = [PHP_BINARY, '-r', $code, $path];

            $this->assertStringNotContainsString($secret, implode(' ', $command));

            $process = $this->startProcess($command);
            $result = $this->collectProcess($process);

            $this->assertSame(0, $result['exit_code']);
            $this->assertSame(hash('sha256', $secret), $result['stdout']);
            $this->assertFileDoesNotExist($path);
            $this->assertDirectoryDoesNotExist(dirname($path));
        } finally {
            $input->cleanup();
        }
    }

    public function test_payload_is_removed_even_when_process_startup_fails(): void
    {
        $input = ProtectedProcessInput::create(['secret' => 'startup-failure-secret']);
        $path = $input->path();
        $directory = $input->directory();
        $pipes = [];

        try {
            $process = @proc_open(
                [PHP_BINARY, '/chemin/inexistant/worker.php', $path],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                $this->projectRoot(),
            );

            if (is_resource($process)) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_close($process);
            }
        } finally {
            $input->cleanup();
        }

        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function test_read_refuses_path_outside_protected_root(): void
    {
        $path = $this->projectRoot().'/README.md';

        $this->expectException(RuntimeException::class);
        ProtectedProcessInput::readAndConsume($path);
    }

    public function test_cleanup_is_idempotent_and_removes_remaining_resources(): void
    {
        $input = ProtectedProcessInput::create(['secret' => 'cleanup-secret']);
        $path = $input->path();
        $directory = $input->directory();

        $input->cleanup();
        $input->cleanup();

        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist($directory);
    }

    public function test_windows_acl_is_restrictive_and_non_conformant_acl_is_refused(): void
    {
        $this->requireWindows();

        $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .'rc246-acl-test-'.bin2hex(random_bytes(8));

        $this->assertTrue(@mkdir($directory, 0700));

        try {
            try {
                WindowsFileAcl::assertRestricted($directory, true);
                $this->fail('Un répertoire avec ACL héritées doit être refusé.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('ACL Windows non restrictives', $exception->getMessage());
            }

            WindowsFileAcl::restrict($directory, true);
            $this->assertRestrictiveWindowsAcl($directory, true);

            $this->runIcacls([$directory, '/grant', '*S-1-1-0:R']);

            try {
                WindowsFileAcl::assertRestricted($directory, true);
                $this->fail('Une ACL Windows élargie doit être refusée.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('ACL Windows non restrictives', $exception->getMessage());
            }

            try {
                WindowsFileAcl::restrict($directory, true);
                $this->fail('Une ACL Windows non conforme ne doit pas être acceptée silencieusement.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('ACL Windows non restrictives', $exception->getMessage());
            }
        } finally {
            @rmdir($directory);
        }

        $this->assertDirectoryDoesNotExist($directory);
    }

    public function test_windows_acl_tampering_is_refused_before_reading_payload(): void
    {
        $this->requireWindows();

        $input = ProtectedProcessInput::create(['secret' => 'acl-tamper-secret']);
        $path = $input->path();

        try {
            $this->runIcacls([$path, '/grant', '*S-1-1-0:R']);

            try {
                ProtectedProcessInput::readAndConsume($path);
                $this->fail('Un canal temporaire avec ACL élargie ne doit pas être lu.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('ACL Windows non restrictives', $exception->getMessage());
            }

            $this->assertFileExists($path);
        } finally {
            $input->cleanup();
        }

        $this->assertFileDoesNotExist($path);
    }

    public function test_orphan_cleanup_removes_stale_files_but_never_active_process_files(): void
    {
        $script = 'require '.var_export($this->projectRoot().'/vendor/autoload.php', true).';'
            .'$input = Tests\\Support\\Process\\ProtectedProcessInput::create(["secret" => "orphan-secret"]);'
            .'echo $input->path(), PHP_EOL;'
            .'fflush(STDOUT);'
            .'sleep(30);';
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->projectRoot(),
        );

        $this->assertIsResource($process);

        try {
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 20);
            $path = trim((string) fgets($pipes[1]));
            $this->assertNotSame('', $path);
            $this->assertFileExists($path);

            $directory = dirname($path);
            @touch($path, time() - 3600);
            @touch($directory, time() - 3600);

            ProtectedProcessInput::cleanupOrphans();

            $this->assertFileExists($path, 'Un fichier encore utilisé par un processus actif ne doit pas être supprimé.');
            $this->assertDirectoryExists($directory);

            proc_terminate($process, 9);

            foreach ([$pipes[1], $pipes[2]] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            proc_close($process);
            $process = null;

            $this->assertFileExists($path);
            @touch($path, time() - 3600);
            @touch($directory, time() - 3600);

            ProtectedProcessInput::cleanupOrphans();

            $this->assertFileDoesNotExist($path);
            $this->assertDirectoryDoesNotExist($directory);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }
    }

    private function requireWindows(): void
    {
        if (! WindowsFileAcl::isSupported()) {
            $this->markTestSkipped('Test spécifique aux ACL Windows.');
        }
    }

    private function assertRestrictiveWindowsAcl(string $path, bool $isDirectory): void
    {
        $rules = $this->windowsAclRules($path);

        $this->assertCount(1, $rules, 'L’ACL doit contenir uniquement l’autorisation du compte courant.');
        $rule = $rules[0];
        $this->assertSame($this->currentWindowsSid(), $rule['sid']);
        $this->assertFalse($rule['inherited']);
        $this->assertSame('Allow', $rule['access']);
        $this->assertSame(2032127, $rule['rights']);

        if ($isDirectory) {
            $this->assertStringContainsString('ContainerInherit', $rule['inheritance']);
            $this->assertStringContainsString('ObjectInherit', $rule['inheritance']);
        } else {
            $this->assertSame('None', $rule['inheritance']);
        }
    }

    /**
     * @return list<array{sid: string, inherited: bool, access: string, rights: int, inheritance: string}>
     */
    private function windowsAclRules(string $path): array
    {
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$acl = Get-Acl -LiteralPath $env:RC246_TEST_ACL_TARGET
$rules = @($acl.Access | ForEach-Object {
    $sid = $_.IdentityReference.Translate([System.Security.Principal.SecurityIdentifier]).Value
    [pscustomobject]@{
        sid = [string]$sid
        inherited = [bool]$_.IsInherited
        access = [string]$_.AccessControlType
        rights = [int64]$_.FileSystemRights
        inheritance = [string]$_.InheritanceFlags
    }
})
ConvertTo-Json -InputObject @($rules) -Compress
POWERSHELL;

        $process = new Process(
            [
                'powershell.exe',
                '-NoProfile',
                '-NonInteractive',
                '-ExecutionPolicy',
                'Bypass',
                '-EncodedCommand',
                base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8')),
            ],
            $this->projectRoot(),
            ['RC246_TEST_ACL_TARGET' => $path],
            null,
            15,
        );
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Lecture des ACL Windows impossible.');

        $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        if (isset($decoded['sid'])) {
            $decoded = [$decoded];
        }

        $rules = [];

        foreach ($decoded as $rule) {
            $this->assertIsArray($rule);
            $rules[] = [
                'sid' => (string) $rule['sid'],
                'inherited' => (bool) $rule['inherited'],
                'access' => (string) $rule['access'],
                'rights' => (int) $rule['rights'],
                'inheritance' => (string) $rule['inheritance'],
            ];
        }

        return $rules;
    }

    private function currentWindowsSid(): string
    {
        $process = new Process(
            ['whoami.exe', '/user', '/fo', 'csv', '/nh'],
            $this->projectRoot(),
            null,
            null,
            15,
        );
        $process->run();
        $this->assertTrue($process->isSuccessful());

        $this->assertSame(1, preg_match('/"?(S-\d-\d+(?:-\d+)+)"?/', $process->getOutput(), $matches));

        return $matches[1];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runIcacls(array $arguments): void
    {
        $process = new Process(
            ['icacls.exe', ...$arguments],
            $this->projectRoot(),
            null,
            null,
            15,
        );
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Commande icacls en échec.');
    }

    private function startProcess(array $command)
    {
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->projectRoot(),
        );

        $this->assertIsResource($process);

        fclose($pipes[0]);

        return [$process, $pipes[1], $pipes[2]];
    }

    /**
     * @param  array{0: resource, 1: resource, 2: resource}  $process
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function collectProcess(array $process): array
    {
        [$handle, $stdoutPipe, $stderrPipe] = $process;
        $stdout = stream_get_contents($stdoutPipe);
        $stderr = stream_get_contents($stderrPipe);

        fclose($stdoutPipe);
        fclose($stderrPipe);

        return [
            'exit_code' => proc_close($handle),
            'stdout' => is_string($stdout) ? trim($stdout) : '',
            'stderr' => is_string($stderr) ? trim($stderr) : '',
        ];
    }

    private function projectRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
