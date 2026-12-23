<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Backup\BackupState;
use App\Shared\Audit\Backup\BackupStateStore;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupStateTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-state-'.Str::random(12);
        BackupFilesystem::ensurePrivateDirectory($this->directory);
    }

    protected function tearDown(): void
    {
        try {
            BackupFilesystem::deleteTree($this->directory);
        } catch (\Throwable) {
            // Nettoyage de test best-effort.
        }

        parent::tearDown();
    }

    public function test_full_sequence_is_the_only_allowed_progression(): void
    {
        $order = [
            BackupState::Initialized,
            BackupState::SourceReady,
            BackupState::ApplicationResumed,
            BackupState::Encrypted,
            BackupState::Uploaded,
            BackupState::Verified,
            BackupState::Completed,
        ];

        foreach ($order as $index => $state) {
            $next = $order[$index + 1] ?? null;

            if ($next === null) {
                $this->assertFalse($state->canTransitionTo(BackupState::Initialized));
                $this->assertFalse($state->canTransitionTo(BackupState::Completed));

                continue;
            }

            $this->assertTrue($state->canTransitionTo($next));

            foreach ($order as $other) {
                if ($other !== $next) {
                    $this->assertFalse($state->canTransitionTo($other));
                }
            }
        }
    }

    public function test_state_store_persists_transitions_and_error_without_state_regression(): void
    {
        $store = new BackupStateStore;
        $backupId = strtolower((string) Str::uuid());

        $initial = $store->initialize($this->directory, $backupId, 'production', [
            'state' => 'COMPLETED',
            'backup_id' => 'identifiant-forcé',
            'note' => 'initiale',
        ]);

        $this->assertSame(BackupState::Initialized->value, $initial['state']);
        $this->assertSame($backupId, $initial['backup_id']);
        $this->assertSame('initiale', $initial['note']);

        $sourceReady = $store->transition($this->directory, $backupId, BackupState::SourceReady, [
            'manifest_sha256' => str_repeat('a', 64),
            'backup_id' => 'identifiant-forcé',
        ]);
        $this->assertSame(BackupState::SourceReady->value, $sourceReady['state']);
        $this->assertSame($backupId, $sourceReady['backup_id']);
        $this->assertSame(str_repeat('a', 64), $sourceReady['manifest_sha256']);

        $this->assertThrowsBackup(fn () => $store->transition(
            $this->directory,
            $backupId,
            BackupState::Completed,
        ));

        $withError = $store->recordError($this->directory, $backupId, "Erreur\navec\tcontrôle\x01 et ".str_repeat('x', 400));
        $this->assertSame(BackupState::SourceReady->value, $withError['state']);
        $this->assertIsString($withError['error']);
        $this->assertStringNotContainsString("\n", $withError['error']);
        $this->assertLessThanOrEqual(300, mb_strlen($withError['error']));

        $this->assertThrowsBackup(fn () => $store->initialize($this->directory, $backupId, 'production'));
        $this->assertThrowsBackup(fn () => $store->initialize($this->directory, 'pas-un-uuid', 'production'));
    }

    private function assertThrowsBackup(callable $callback): void
    {
        try {
            $callback();
        } catch (BackupException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Une BackupException était attendue.');
    }
}
