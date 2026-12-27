<?php

namespace Tests\Fixtures\Audit\Backup;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Contracts\BackupApplicationGate;

final class FakeBackupApplicationGate implements BackupApplicationGate
{
    public bool $paused = false;

    public int $pauseCalls = 0;

    public int $resumeCalls = 0;

    public bool $resumed = true;

    public bool $failPause = false;

    public bool $failResume = false;

    /** @var list<string> */
    public array $events = [];

    /** @var list<string> */
    public array $operationalLimits = [];

    /** @var list<array{stage: string, message: string}> */
    public array $resumeErrors = [];

    public function pause(): void
    {
        $this->pauseCalls++;
        $this->events[] = 'pause';

        if ($this->failPause) {
            throw new BackupException('Mise en pause simulée en échec.');
        }

        $this->paused = true;
        $this->resumed = false;
    }

    public function resume(): void
    {
        $this->resumeCalls++;
        $this->events[] = 'resume';

        if ($this->failResume) {
            $this->resumeErrors = [[
                'stage' => 'worker_resume',
                'message' => 'Reprise simulée en échec.',
            ]];
            $this->paused = true;
            $this->resumed = false;

            throw new BackupException('Reprise simulée en échec.');
        }

        $this->paused = false;
        $this->resumed = true;
    }

    public function verifyResumed(): bool
    {
        return $this->resumed && ! $this->paused;
    }

    public function isPaused(): bool
    {
        return $this->paused;
    }

    public function operationalLimits(): array
    {
        return $this->operationalLimits;
    }

    public function lastResumeErrors(): array
    {
        return $this->resumeErrors;
    }
}
