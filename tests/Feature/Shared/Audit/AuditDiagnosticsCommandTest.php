<?php

namespace Tests\Feature\Shared\Audit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditDiagnosticsCommandTest extends TestCase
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
        ]);
    }

    public function test_status_reports_operational_system_and_does_not_write_or_send(): void
    {
        Mail::fake();

        $this->artisan('audit:status')
            ->expectsOutputToContain('Base de données')
            ->expectsOutputToContain('Stockage Audit')
            ->expectsOutputToContain('Déduplication')
            ->expectsOutputToContain('Mailer d’alerte')
            ->expectsOutputToContain('Destinataires')
            ->expectsOutputToContain('État général : opérationnel')
            ->assertSuccessful();

        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertNothingSent();
    }

    public function test_check_passes_when_all_required_components_are_valid(): void
    {
        Mail::fake();

        $this->artisan('audit:check')
            ->expectsOutputToContain('Connexion base de données')
            ->expectsOutputToContain('Stockage Audit (activity_log)')
            ->expectsOutputToContain('Lecture des événements Audit')
            ->expectsOutputToContain('Store de déduplication')
            ->expectsOutputToContain('Configuration des alertes')
            ->expectsOutputToContain('Configuration du mailer d’alerte')
            ->expectsOutputToContain('Destinataires des alertes')
            ->expectsOutputToContain('0 échec(s)')
            ->assertSuccessful();

        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertNothingSent();
    }

    public function test_status_is_unavailable_and_check_fails_when_database_is_unavailable(): void
    {
        $previousDefault = config('database.default');
        config()->set('database.default', 'missing_audit_database');

        try {
            $this->artisan('audit:status')
                ->expectsOutputToContain('Connexion indisponible')
                ->expectsOutputToContain('État général : indisponible')
                ->assertFailed();

            $this->artisan('audit:check')
                ->expectsOutputToContain('Connexion indisponible')
                ->expectsOutputToContain('Non évalué : base indisponible.')
                ->expectsOutputToContain('Store de déduplication')
                ->expectsOutputToContain('Configuration du mailer d’alerte')
                ->expectsOutputToContain('1 destinataire(s)')
                ->assertFailed();
        } finally {
            config()->set('database.default', $previousDefault);
        }
    }

    public function test_check_fails_when_activity_log_table_is_absent_and_other_checks_still_run(): void
    {
        $this->withBrokenAuditDatabase(function (): void {
            $this->artisan('audit:check')
                ->expectsOutputToContain('Table activity_log absente.')
                ->expectsOutputToContain('Store de déduplication')
                ->expectsOutputToContain('Configuration du mailer d’alerte')
                ->expectsOutputToContain('Destinataires des alertes')
                ->assertFailed();

            $this->artisan('audit:status')
                ->expectsOutputToContain('Stockage Audit')
                ->expectsOutputToContain('État général : indisponible')
                ->assertFailed();
        });
    }

    public function test_check_fails_when_activity_log_structure_is_incomplete(): void
    {
        $this->withBrokenAuditDatabase(function (): void {
            Schema::connection('audit_diagnostics_broken')->create('activity_log', function ($table): void {
                $table->id();
            });

            $this->artisan('audit:check')
                ->expectsOutputToContain('Colonnes manquantes')
                ->expectsOutputToContain('Store de déduplication')
                ->expectsOutputToContain('Configuration du mailer d’alerte')
                ->assertFailed();
        });
    }

    public function test_status_is_degraded_and_check_fails_when_dedup_store_is_unavailable(): void
    {
        config()->set('audit.alerts.dedup_store', 'missing_audit_store');

        $this->artisan('audit:status')
            ->expectsOutputToContain('Déduplication')
            ->expectsOutputToContain('missing_audit_store indisponible')
            ->expectsOutputToContain('État général : dégradé')
            ->assertFailed();

        $this->artisan('audit:check')
            ->expectsOutputToContain('Store missing_audit_store indisponible')
            ->expectsOutputToContain('Connexion base de données')
            ->assertFailed();
    }

    public function test_status_is_degraded_and_check_fails_when_alert_smtp_configuration_is_invalid(): void
    {
        config()->set('audit.alerts.mailer', 'log');

        $this->artisan('audit:status')
            ->expectsOutputToContain('Mailer d’alerte')
            ->expectsOutputToContain('transport log est interdit')
            ->expectsOutputToContain('État général : dégradé')
            ->assertFailed();

        $this->artisan('audit:check')
            ->expectsOutputToContain('Mailer d’alerte invalide')
            ->expectsOutputToContain('Connexion base de données')
            ->assertFailed();
    }

    public function test_diagnostics_do_not_expose_configuration_secrets(): void
    {
        config()->set([
            'database.connections.sqlite.password' => 'database-secret-must-not-leak',
            'mail.mailers.smtp.password' => 'smtp-secret-must-not-leak',
        ]);

        Artisan::call('audit:status');
        $statusOutput = Artisan::output();

        Artisan::call('audit:check');
        $checkOutput = Artisan::output();

        foreach ([$statusOutput, $checkOutput] as $output) {
            $this->assertStringNotContainsString('database-secret-must-not-leak', $output);
            $this->assertStringNotContainsString('smtp-secret-must-not-leak', $output);
        }
    }

    /**
     * @param  callable(): void  $callback
     */
    private function withBrokenAuditDatabase(callable $callback): void
    {
        $previousDefault = config('database.default');

        config()->set('database.connections.audit_diagnostics_broken', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('audit_diagnostics_broken');
        config()->set('database.default', 'audit_diagnostics_broken');

        try {
            $callback();
        } finally {
            config()->set('database.default', $previousDefault);
            DB::purge('audit_diagnostics_broken');
        }
    }
}
