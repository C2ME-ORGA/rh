<?php

namespace App\Shared\Audit\Backup;

use Throwable;

final class ProcessRunner
{
    /**
     * @param  list<string>  $command
     * @return array{exit_code: int, stderr: string}
     */
    public function run(array $command, ?string $stdinPath = null, ?string $stdoutPath = null): array
    {
        $stderrPath = tempnam(sys_get_temp_dir(), 'audit-backup-stderr-');

        if ($stderrPath === false) {
            throw new BackupException('Création du fichier de sortie d’erreur temporaire impossible.');
        }

        @chmod($stderrPath, 0600);
        $ownedStdoutPath = null;

        if ($stdoutPath === null) {
            $ownedStdoutPath = tempnam(sys_get_temp_dir(), 'audit-backup-stdout-');

            if ($ownedStdoutPath === false) {
                @unlink($stderrPath);

                throw new BackupException('Création du fichier de sortie temporaire impossible.');
            }

            @chmod($ownedStdoutPath, 0600);
        }

        $effectiveStdoutPath = $stdoutPath ?? $ownedStdoutPath;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $effectiveStdoutPath, 'wb'],
            2 => ['file', $stderrPath, 'wb'],
        ];

        $process = proc_open($command, $descriptors, $pipes, base_path());

        if (! is_resource($process)) {
            @unlink($stderrPath);

            if ($ownedStdoutPath !== null) {
                @unlink($ownedStdoutPath);
            }

            throw new BackupException('Lancement du processus externe impossible.');
        }

        $processError = null;
        $exitCode = -1;
        $stderr = '';

        try {
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                try {
                    if ($stdinPath !== null) {
                        $input = fopen($stdinPath, 'rb');

                        if ($input === false) {
                            throw new BackupException('Lecture du fichier d’entrée du processus impossible.');
                        }

                        try {
                            if (@stream_copy_to_stream($input, $pipes[0]) === false) {
                                throw new BackupException('Alimentation du processus externe impossible.');
                            }
                        } finally {
                            fclose($input);
                        }
                    }
                } finally {
                    fclose($pipes[0]);
                }
            }
        } catch (Throwable $exception) {
            $processError = $exception;
        } finally {
            $exitCode = proc_close($process);
            $stderrContent = file_get_contents($stderrPath);
            $stderr = $stderrContent === false ? '' : $stderrContent;

            if ($ownedStdoutPath !== null) {
                @unlink($ownedStdoutPath);
            }

            @unlink($stderrPath);
        }

        if ($processError instanceof Throwable) {
            throw $processError;
        }

        return [
            'exit_code' => $exitCode,
            'stderr' => $stderr,
        ];
    }
}
