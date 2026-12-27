<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use Tests\TestCase;

class AuditCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function recordOldEvent(): void
    {
        $this->app->make(AuditLogger::class)->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            occurredAt: CarbonImmutable::now()->subDays(400),
        ));

        $this->assertDatabaseCount('activity_log', 1);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function runCleanup(array $options): void
    {
        try {
            $exitCode = Artisan::call('activitylog:clean', $options);

            $this->assertNotSame(0, $exitCode, Artisan::output());
        } catch (LogicException $exception) {
            $this->assertStringContainsString('purge', $exception->getMessage());
        }
    }

    public function test_cleanup_command_without_days_cannot_delete_events(): void
    {
        $this->recordOldEvent();

        $this->runCleanup(['--force' => true]);

        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_cleanup_command_with_days_cannot_delete_events(): void
    {
        $this->recordOldEvent();

        $this->runCleanup(['--days' => 1]);

        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_cleanup_command_with_days_and_force_cannot_delete_events(): void
    {
        $this->recordOldEvent();

        $this->runCleanup(['--days' => 1, '--force' => true]);

        $this->assertDatabaseCount('activity_log', 1);
    }
}
