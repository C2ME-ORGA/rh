<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Actions\DisabledActivityLogCleanupAction;
use App\Shared\Audit\Actions\DisabledLogActivityAction;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Providers\AuditServiceProvider;
use App\Shared\Audit\Services\SpatieAuditLogger;
use App\Shared\Audit\Support\AuditContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_provider_is_registered_once_in_the_application(): void
    {
        $configuredProviders = require base_path('bootstrap/providers.php');
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        $this->assertSame(
            1,
            count(array_keys($configuredProviders, AuditServiceProvider::class, true)),
        );
        $this->assertContains(AuditServiceProvider::class, $loadedProviders);
        $this->assertSame(
            1,
            count(array_keys($loadedProviders, AuditServiceProvider::class, true)),
        );
    }

    public function test_audit_contract_resolves_to_spatie_implementation(): void
    {
        $logger = $this->app->make(AuditLogger::class);

        $this->assertInstanceOf(SpatieAuditLogger::class, $logger);
    }

    public function test_audit_context_is_registered_as_scoped_service(): void
    {
        $first = $this->app->make(AuditContext::class);
        $second = $this->app->make(AuditContext::class);

        $this->assertSame($first, $second);
    }

    public function test_activitylog_configuration_disables_automatic_cleanup_and_buffering(): void
    {
        $this->assertTrue(config('activitylog.enabled'));
        $this->assertNull(config('activitylog.clean_after_days'));
        $this->assertSame('audit', config('activitylog.default_log_name'));
        $this->assertSame(AuditActivity::class, config('activitylog.activity_model'));
        $this->assertFalse(config('activitylog.buffer.enabled'));
        $this->assertSame(
            DisabledLogActivityAction::class,
            config('activitylog.actions.log_activity'),
        );
        $this->assertSame(
            DisabledActivityLogCleanupAction::class,
            config('activitylog.actions.clean_log'),
        );
    }

    public function test_activity_log_migration_creates_expected_columns_and_indexes(): void
    {
        $this->assertTrue(Schema::hasTable('activity_log'));
        $this->assertTrue(Schema::hasColumns('activity_log', [
            'id',
            'event_uuid',
            'log_name',
            'description',
            'subject_type',
            'subject_id',
            'event',
            'causer_type',
            'causer_id',
            'correlation_id',
            'attribute_changes',
            'properties',
            'created_at',
            'updated_at',
        ]));

        $indexes = Schema::getIndexes('activity_log');
        $uniqueColumns = [];
        $indexedColumns = [];

        foreach ($indexes as $index) {
            foreach ($index['columns'] as $column) {
                $indexedColumns[] = $column;

                if ($index['unique']) {
                    $uniqueColumns[] = $column;
                }
            }
        }

        $this->assertContains('event_uuid', $uniqueColumns);
        $this->assertContains('correlation_id', $indexedColumns);
    }

    public function test_old_events_are_not_purged_by_default_cleanup_command_or_scheduler(): void
    {
        $logger = $this->app->make(AuditLogger::class);

        $logger->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            outcome: AuditOutcome::Success,
            occurredAt: CarbonImmutable::now()->subDays(400),
        ));

        $this->assertDatabaseCount('activity_log', 1);

        $exitCode = Artisan::call('activitylog:clean', ['--force' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('positive integer', Artisan::output());
        $this->assertDatabaseCount('activity_log', 1);

        $scheduleEvents = $this->app->make(Schedule::class)->events();

        foreach ($scheduleEvents as $event) {
            $this->assertStringNotContainsString('activitylog:clean', (string) $event->command);
        }
    }
}
