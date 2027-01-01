<?php

namespace Tests\Unit\Support\Process;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Process\ProtectedProcessInput;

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
