<?php

namespace App\Shared\Audit\Backup;

use Carbon\CarbonImmutable;
use JsonException;
use Throwable;

final class BackupStateStore
{
    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function initialize(string $workingDir, string $backupId, string $environment, array $metadata = []): array
    {
        $backupId = (new BackupObjectLayout)->assertBackupId($backupId);
        $directory = $this->backupDirectory($workingDir, $backupId);
        BackupFilesystem::ensurePrivateDirectory($directory);
        $statePath = $this->statePath($workingDir, $backupId);

        if (is_file($statePath)) {
            throw new BackupException('Une sauvegarde portant cet identifiant existe déjà.');
        }

        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
        $state = [
            ...$metadata,
            'backup_id' => $backupId,
            'environment' => $environment,
            'state' => BackupState::Initialized->value,
            'created_at_utc' => $now,
            'updated_at_utc' => $now,
            'error' => null,
        ];

        $this->write($statePath, $state);

        return $state;
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $workingDir, string $backupId): array
    {
        $backupId = (new BackupObjectLayout)->assertBackupId($backupId);
        $path = $this->statePath($workingDir, $backupId);

        if (! is_file($path)) {
            throw new BackupException('État de sauvegarde introuvable.');
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new BackupException('Lecture de l’état de sauvegarde impossible.');
        }

        try {
            $state = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackupException('État de sauvegarde corrompu.');
        }

        if (
            ! is_array($state)
            || ($state['backup_id'] ?? null) !== $backupId
            || ! isset($state['state'])
            || BackupState::tryFrom((string) $state['state']) === null
        ) {
            throw new BackupException('État de sauvegarde invalide.');
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function transition(
        string $workingDir,
        string $backupId,
        BackupState $next,
        array $changes = [],
    ): array {
        $backupId = (new BackupObjectLayout)->assertBackupId($backupId);
        $state = $this->load($workingDir, $backupId);
        $current = BackupState::from((string) $state['state']);

        if (! $current->canTransitionTo($next)) {
            throw new BackupException("Transition d’état interdite : {$current->value} → {$next->value}.");
        }

        $state = [
            ...$state,
            ...$changes,
            'backup_id' => $backupId,
            'state' => $next->value,
            'updated_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'error' => null,
        ];

        $this->write($this->statePath($workingDir, $backupId), $state);

        return $state;
    }

    /**
     * @return array<string, mixed>
     */
    public function recordError(string $workingDir, string $backupId, string $message): array
    {
        $backupId = (new BackupObjectLayout)->assertBackupId($backupId);
        $state = $this->load($workingDir, $backupId);
        $message = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message) ?? '');

        if (mb_strlen($message) > 300) {
            $message = mb_substr($message, 0, 299).'…';
        }

        $state = [
            ...$state,
            'backup_id' => $backupId,
            'error' => $message === '' ? 'Erreur technique.' : $message,
            'updated_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
        ];

        $this->write($this->statePath($workingDir, $backupId), $state);

        return $state;
    }

    public function backupDirectory(string $workingDir, string $backupId): string
    {
        $backupId = (new BackupObjectLayout)->assertBackupId($backupId);

        return rtrim($workingDir, '/\\').DIRECTORY_SEPARATOR.$backupId;
    }

    private function statePath(string $workingDir, string $backupId): string
    {
        return $this->backupDirectory($workingDir, $backupId).DIRECTORY_SEPARATOR.'state.json';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function write(string $path, array $state): void
    {
        try {
            $json = json_encode(
                $state,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            )."\n";
        } catch (JsonException $exception) {
            throw new BackupException('Sérialisation de l’état impossible.', 0, $exception);
        }

        $temp = $path.'.tmp-'.bin2hex(random_bytes(6));
        $handle = fopen($temp, 'wb');

        if ($handle === false) {
            throw new BackupException('Écriture de l’état de sauvegarde impossible.');
        }

        try {
            $written = 0;

            while ($written < strlen($json)) {
                $count = fwrite($handle, substr($json, $written));

                if ($count === false || $count === 0) {
                    throw new BackupException('Écriture de l’état de sauvegarde impossible.');
                }

                $written += $count;
            }

            fflush($handle);

            if (function_exists('fsync')) {
                @fsync($handle);
            }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($temp);

            throw $exception;
        }

        fclose($handle);
        @chmod($temp, 0600);

        if (! @rename($temp, $path)) {
            @unlink($path);

            if (! @rename($temp, $path)) {
                @unlink($temp);

                throw new BackupException('Publication atomique de l’état impossible.');
            }
        }
    }
}
