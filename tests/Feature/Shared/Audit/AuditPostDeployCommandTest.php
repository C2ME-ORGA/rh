<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditPostDeployCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => ['ops@example.test'],
            'mail.from.address' => 'alerts@example.test',
            'app.url' => 'https://rh.test',
        ]);

        Mail::fake();
        Http::fake([
            'https://rh.test/up' => Http::response('OK', 200),
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{exit: int, output: string, report: array<string, mixed>}
     */
    private function runJson(array $options = []): array
    {
        $exitCode = Artisan::call('audit:post-deploy', ['--json' => true, ...$options]);
        $output = Artisan::output();
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return [
            'exit' => $exitCode,
            'output' => $output,
            'report' => $decoded,
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function check(array $report, string $id): array
    {
        foreach ($report['checks'] as $check) {
            if (($check['id'] ?? null) === $id) {
                return $check;
            }
        }

        $this->fail("Contrôle {$id} absent du rapport.");
    }

    public function test_healthy_json_report_is_valid_and_contains_all_controls(): void
    {
        $result = $this->runJson();

        $this->assertSame(0, $result['exit']);
        $this->assertSame('healthy', $result['report']['status']);
        $this->assertFalse($result['report']['strict']);
        $this->assertCount(16, $result['report']['checks']);
        $this->assertStringStartsWith('{', ltrim($result['output']));
        $this->assertStringEndsWith('}', trim($result['output']));

        foreach ($result['report']['checks'] as $check) {
            $this->assertSame('passed', $check['status'], "Contrôle {$check['id']} non passé.");
            $this->assertIsNumeric($check['duration_ms']);
        }

        $this->assertTrue($this->check($result['report'], 'http_health')['required'] === false);
        $this->assertTrue($this->check($result['report'], 'queue_connection')['required'] === false);
        $this->assertTrue($this->check($result['report'], 'database')['required'] === true);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://rh.test/up');
        Mail::assertNothingSent();
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_human_output_reports_general_status(): void
    {
        $exitCode = Artisan::call('audit:post-deploy');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Statut général : healthy', $output);
        $this->assertStringContainsString('filament_authorization', $output);
        $this->assertStringContainsString('queue_connection', $output);
    }

    public function test_database_unavailable_fails_required_controls_without_hiding_other_checks(): void
    {
        $previousDefault = config('database.default');
        config()->set('database.default', 'missing_post_deploy_database');

        try {
            $result = $this->runJson();
        } finally {
            config()->set('database.default', $previousDefault);
        }

        $this->assertSame(1, $result['exit']);
        $this->assertSame('failed', $result['report']['status']);
        $this->assertSame('failed', $this->check($result['report'], 'database')['status']);
        $this->assertSame('skipped', $this->check($result['report'], 'activity_log')['status']);
        $this->assertSame('skipped', $this->check($result['report'], 'migrations')['status']);
        $this->assertSame('skipped', $this->check($result['report'], 'audit_read')['status']);
        $this->assertSame('passed', $this->check($result['report'], 'dedup_store')['status']);
        $this->assertSame('passed', $this->check($result['report'], 'alert_mailer')['status']);
        $this->assertSame('passed', $this->check($result['report'], 'alert_recipients')['status']);
        $this->assertSame('passed', $this->check($result['report'], 'filament_authorization')['status']);
    }

    public function test_missing_activity_log_table_fails_database_category(): void
    {
        $this->withBrokenAuditDatabase(function (): void {
            $result = $this->runJson();

            $this->assertSame(1, $result['exit']);
            $this->assertSame('failed', $result['report']['status']);
            $this->assertSame('passed', $this->check($result['report'], 'database')['status']);
            $activityLog = $this->check($result['report'], 'activity_log');
            $this->assertSame('failed', $activityLog['status']);
            $this->assertStringContainsString('Table activity_log absente', $activityLog['summary']);
            $this->assertSame('skipped', $this->check($result['report'], 'audit_read')['status']);
        });
    }

    public function test_incomplete_activity_log_structure_fails_database_category(): void
    {
        $this->withBrokenAuditDatabase(function (): void {
            Schema::connection('audit_post_deploy_broken')->create('activity_log', function ($table): void {
                $table->id();
            });

            $result = $this->runJson();

            $this->assertSame(1, $result['exit']);
            $activityLog = $this->check($result['report'], 'activity_log');
            $this->assertSame('failed', $activityLog['status']);
            $this->assertStringContainsString('Colonnes manquantes', $activityLog['summary']);
        });
    }

    public function test_pending_migrations_fail_without_running_migrations(): void
    {
        $deleted = DB::table('migrations')->orderByDesc('id')->limit(1)->delete();

        $this->assertSame(1, $deleted);

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $this->assertSame('failed', $result['report']['status']);
        $this->assertSame('passed', $this->check($result['report'], 'database')['status']);
        $this->assertSame('passed', $this->check($result['report'], 'activity_log')['status']);
        $migrations = $this->check($result['report'], 'migrations');
        $this->assertSame('failed', $migrations['status']);
        $this->assertStringContainsString('migration(s) non appliquée(s)', $migrations['summary']);
    }

    public function test_unavailable_dedup_store_fails_required_redis_check(): void
    {
        config()->set('audit.alerts.dedup_store', 'missing_post_deploy_store');

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $this->assertSame('failed', $result['report']['status']);
        $dedup = $this->check($result['report'], 'dedup_store');
        $this->assertSame('failed', $dedup['status']);
        $this->assertStringContainsString('missing_post_deploy_store indisponible', $dedup['summary']);
    }

    public function test_log_mailer_is_rejected(): void
    {
        config()->set('audit.alerts.mailer', 'log');

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $this->assertSame('failed', $result['report']['status']);
        $mailer = $this->check($result['report'], 'alert_mailer');
        $this->assertSame('failed', $mailer['status']);
        $this->assertStringContainsString('transport log est interdit', $mailer['summary']);
    }

    public function test_failover_chain_reduced_to_log_is_rejected(): void
    {
        config()->set('mail.mailers.failover_log_only', [
            'transport' => 'failover',
            'mailers' => ['log'],
        ]);
        config()->set('audit.alerts.mailer', 'failover_log_only');

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $mailer = $this->check($result['report'], 'alert_mailer');
        $this->assertSame('failed', $mailer['status']);
        $this->assertStringContainsString('Chaîne failover non livrante', $mailer['summary']);
    }

    public function test_missing_recipients_fail_required_alert_check(): void
    {
        config()->set('audit.alerts.fallback_recipients', []);

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $recipients = $this->check($result['report'], 'alert_recipients');
        $this->assertSame('failed', $recipients['status']);
        $this->assertStringContainsString('Aucun destinataire', $recipients['summary']);
    }

    public function test_missing_filament_admin_panel_fails_panel_check(): void
    {
        $this->app->instance(PanelRegistry::class, new class extends PanelRegistry
        {
            public function get(?string $id = null, bool $isStrict = true): ?Panel
            {
                return null;
            }
        });

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $panel = $this->check($result['report'], 'filament_panel');
        $this->assertSame('failed', $panel['status']);
        $this->assertStringContainsString('Panel d’administration Filament introuvable', $panel['summary']);
    }

    public function test_permissive_authorization_configuration_is_detected(): void
    {
        Gate::before(fn (): bool => true);

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $authorization = $this->check($result['report'], 'filament_authorization');
        $this->assertSame('failed', $authorization['status']);
        $this->assertStringContainsString('permissive', $authorization['summary']);
    }

    public function test_unavailable_queue_degrades_and_strict_mode_fails(): void
    {
        config()->set('queue.default', 'missing_queue_connection');

        $degraded = $this->runJson();

        $this->assertSame(0, $degraded['exit']);
        $this->assertSame('degraded', $degraded['report']['status']);
        $queue = $this->check($degraded['report'], 'queue_connection');
        $this->assertSame('warning', $queue['status']);
        $this->assertFalse($queue['required']);

        $strict = $this->runJson(['--strict' => true]);

        $this->assertSame(1, $strict['exit']);
        $this->assertSame('failed', $strict['report']['status']);
        $this->assertTrue($strict['report']['strict']);
    }

    public function test_http_control_is_skipped_when_not_applicable_and_degrades_health(): void
    {
        config()->set('app.url', '');

        $result = $this->runJson();

        $this->assertSame(0, $result['exit']);
        $this->assertSame('degraded', $result['report']['status']);
        $http = $this->check($result['report'], 'http_health');
        $this->assertSame('skipped', $http['status']);
        $this->assertFalse($http['required']);
        $this->assertStringContainsString('Contrôle non applicable', $http['summary']);

        $strict = $this->runJson(['--strict' => true]);

        $this->assertSame(0, $strict['exit']);
        $this->assertSame('degraded', $strict['report']['status']);
    }

    public function test_http_connection_failure_is_distinguished_as_not_applicable(): void
    {
        Http::swap(new Factory);
        Http::fake(fn (): never => throw new ConnectionException('Serveur absent'));

        $result = $this->runJson();

        $this->assertSame(0, $result['exit']);
        $this->assertSame('degraded', $result['report']['status']);
        $http = $this->check($result['report'], 'http_health');
        $this->assertSame('skipped', $http['status']);
        $this->assertStringContainsString('Contrôle non applicable', $http['summary']);
    }

    public function test_inconsistent_environment_fails_required_environment_check(): void
    {
        config()->set('app.env', 'production');

        $result = $this->runJson();

        $this->assertSame(1, $result['exit']);
        $environment = $this->check($result['report'], 'environment');
        $this->assertSame('failed', $environment['status']);
        $this->assertStringContainsString('incohérent', $environment['summary']);
    }

    public function test_http_failure_is_reported_on_an_accessible_endpoint(): void
    {
        Http::swap(new Factory);
        Http::fake([
            'https://rh.test/up' => Http::response('Service unavailable', 503),
        ]);

        $result = $this->runJson();

        $this->assertSame(0, $result['exit']);
        $this->assertSame('degraded', $result['report']['status']);
        $http = $this->check($result['report'], 'http_health');
        $this->assertSame('failed', $http['status']);
        $this->assertStringContainsString('HTTP 503', $http['summary']);
    }

    public function test_maintenance_mode_fails_required_application_check(): void
    {
        $maintenanceMode = app()->maintenanceMode();
        $maintenanceMode->activate(['secret' => 'must-not-appear']);

        try {
            $result = $this->runJson();
        } finally {
            $maintenanceMode->deactivate();
        }

        $this->assertSame(1, $result['exit']);
        $maintenance = $this->check($result['report'], 'maintenance_mode');
        $this->assertSame('failed', $maintenance['status']);
        $this->assertStringContainsString('Mode maintenance actif', $maintenance['summary']);
        $this->assertStringNotContainsString('must-not-appear', $result['output']);
    }

    public function test_post_deploy_does_not_modify_audit_events_or_existing_dedup_state(): void
    {
        $this->app->make(AuditLogger::class)->record(new AuditEventData(
            action: 'test.post_deploy_probe',
            actorType: AuditActorType::System,
        ));

        $beforeEvent = DB::table('activity_log')->first();
        $dedupState = [
            'severity' => 'critical',
            'nature' => 'Échec d’écriture Audit',
            'state' => 'degraded',
            'last_notified_at' => 100,
            'last_seen_at' => 100,
        ];
        Cache::store('array')->forever('audit-alert:production:audit_write_failed:user.created', $dedupState);

        $result = $this->runJson();

        $this->assertSame(0, $result['exit']);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertEquals($beforeEvent, DB::table('activity_log')->first());
        $this->assertSame(
            $dedupState,
            Cache::store('array')->get('audit-alert:production:audit_write_failed:user.created'),
        );
        Mail::assertNothingSent();
    }

    public function test_invalid_arguments_return_code_two_with_clean_json_error(): void
    {
        $exitCode = Artisan::call('audit:post-deploy', [
            '--json' => true,
            '--health-url' => 'not-a-url',
        ]);
        $output = Artisan::output();
        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(2, $exitCode);
        $this->assertSame('error', $decoded['status']);
        $this->assertArrayHasKey('error', $decoded);
        $this->assertStringStartsWith('{', ltrim($output));
    }

    /**
     * @param  callable(): void  $callback
     */
    private function withBrokenAuditDatabase(callable $callback): void
    {
        $previousDefault = config('database.default');

        config()->set('database.connections.audit_post_deploy_broken', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('audit_post_deploy_broken');
        config()->set('database.default', 'audit_post_deploy_broken');

        try {
            $callback();
        } finally {
            config()->set('database.default', $previousDefault);
            DB::purge('audit_post_deploy_broken');
        }
    }
}
