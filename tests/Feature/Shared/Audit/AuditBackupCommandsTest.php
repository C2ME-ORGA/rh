<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Backup\BackupFilesystem;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Services\AuditBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Fixtures\Audit\Backup\AuditBackupTestSupport;
use Tests\TestCase;

class AuditBackupCommandsTest extends TestCase
{
    use AuditBackupTestSupport;
    use RefreshDatabase;

    /** @var list<string> */
    private array $extraCleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditBackupEnvironment();
    }

    protected function tearDown(): void
    {
        $this->tearDownAuditBackupEnvironment();

        foreach (array_reverse($this->extraCleanup) as $path) {
            try {
                BackupFilesystem::deleteTree($path);
            } catch (\Throwable) {
                // Nettoyage de test best-effort.
            }
        }

        parent::tearDown();
    }

    private function isolatedTarget(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'c2me-cli-restore-'.Str::random(12);
        $this->extraCleanup[] = $path;

        return $path;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{exit: int, output: string, json: array<string, mixed>}
     */
    private function runJson(string $command, array $parameters = []): array
    {
        $exit = Artisan::call($command, ['--json' => true, ...$parameters]);
        $output = Artisan::output();
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return [
            'exit' => $exit,
            'output' => $output,
            'json' => $decoded,
        ];
    }

    public function test_backup_command_success_in_json_and_human_modes(): void
    {
        $result = $this->runJson('audit:backup');

        $this->assertSame(0, $result['exit']);
        $this->assertSame('success', $result['json']['status']);
        $this->assertSame('COMPLETED', $result['json']['state']);
        $this->assertSame('production', $result['json']['environment']);
        $this->assertSame(2, $result['json']['files_count']);
        $this->assertSame([], $result['json']['coherence_limits']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $result['json']['backup_id']);
        $this->assertStringStartsWith('{', ltrim($result['output']));
        $this->assertStringNotContainsString((string) config('audit.backup.master_key'), $result['output']);
        $this->assertStringNotContainsString((string) config('audit.backup.signing_private_key'), $result['output']);

        $humanExit = Artisan::call('audit:backup');
        $humanOutput = Artisan::output();
        $this->assertSame(0, $humanExit);
        $this->assertStringContainsString('Sauvegarde Audit terminée', $humanOutput);
        $this->assertStringContainsString('État : COMPLETED', $humanOutput);
        $this->assertStringContainsString('Reçu signé : backups/production/', $humanOutput);
        $this->assertSame(['encrypted-backup', 'receipt', 'index', 'encrypted-backup', 'receipt', 'index'], $this->fakeStorage->uploadedKinds());
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertNothingSent();
    }

    public function test_backup_command_human_output_displays_coherence_limits(): void
    {
        $this->fakeGate->operationalLimits = ['Requêtes HTTP en cours non drainées.'];

        $exitCode = Artisan::call('audit:backup');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Limites de cohérence à vérifier', $output);
        $this->assertStringContainsString('Requêtes HTTP en cours non drainées.', $output);
    }

    public function test_backup_command_failure_returns_non_zero_json_error_and_alerts_without_leaking_secrets(): void
    {
        $this->fakeStorage->failUploadKind = 'encrypted-backup';

        $result = $this->runJson('audit:backup');

        $this->assertSame(1, $result['exit']);
        $this->assertSame('error', $result['json']['status']);
        $this->assertStringContainsString('Échec de la sauvegarde Audit', (string) $result['json']['error']);
        $this->assertStringContainsString('Téléversement S3 simulé', (string) $result['json']['error']);
        $this->assertStringNotContainsString((string) config('audit.backup.master_key'), $result['output']);
        $this->assertStringNotContainsString((string) config('audit.backup.signing_private_key'), $result['output']);

        $humanExit = Artisan::call('audit:backup');
        $this->assertSame(1, $humanExit);
        $this->assertStringContainsString('Échec de la sauvegarde Audit', Artisan::output());
        $this->assertTrue($this->fakeGate->verifyResumed());
        $this->assertDatabaseCount('activity_log', 0);

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupFailed
                && $mail->incident->action === 'audit.backup',
        );
    }

    public function test_backup_list_command_json_human_empty_and_tampered_index_alert(): void
    {
        $empty = $this->runJson('audit:backup-list');
        $this->assertSame(0, $empty['exit']);
        $this->assertSame('success', $empty['json']['status']);
        $this->assertSame('absent', $empty['json']['index_status']);
        $this->assertFalse($empty['json']['index_published']);
        $this->assertNull($empty['json']['updated_at_utc']);
        $this->assertSame([], $empty['json']['backups']);

        $emptyHuman = Artisan::call('audit:backup-list');
        $this->assertSame(0, $emptyHuman);
        $this->assertStringContainsString('Aucun index de sauvegardes publié', Artisan::output());

        $backup = $this->app->make(AuditBackupService::class)->run();
        $listed = $this->runJson('audit:backup-list');
        $this->assertSame(0, $listed['exit']);
        $this->assertSame('published', $listed['json']['index_status']);
        $this->assertTrue($listed['json']['index_published']);
        $this->assertSame('production', $listed['json']['environment']);
        $this->assertIsString($listed['json']['updated_at_utc']);
        $this->assertCount(1, $listed['json']['backups']);
        $this->assertSame($backup->backupId, $listed['json']['backups'][0]['backup_id']);
        $this->assertSame($backup->objectKey, $listed['json']['backups'][0]['object_key']);

        $human = Artisan::call('audit:backup-list');
        $this->assertSame(0, $human);
        $this->assertStringContainsString(substr($backup->backupId, 0, 8), Artisan::output());

        $this->fakeStorage->tamperLatest($backup->indexKey, '{"format":"invalide"}');
        $tampered = $this->runJson('audit:backup-list');
        $this->assertSame(1, $tampered['exit']);
        $this->assertSame('error', $tampered['json']['status']);
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupVerificationFailed
                && $mail->incident->action === 'audit.backup.list',
        );
    }

    public function test_backup_verify_command_success_failure_invalid_id_and_cleanup(): void
    {
        $invalid = $this->runJson('audit:backup-verify', ['backup' => 'pas-un-uuid']);
        $this->assertSame(2, $invalid['exit']);
        $this->assertSame('error', $invalid['json']['status']);
        Mail::assertNothingSent();

        $backup = $this->app->make(AuditBackupService::class)->run();
        $valid = $this->runJson('audit:backup-verify', ['backup' => $backup->backupId]);
        $this->assertSame(0, $valid['exit']);
        $this->assertSame('success', $valid['json']['status']);
        $this->assertSame($backup->backupId, $valid['json']['backup_id']);
        $this->assertSame($backup->ciphertextSha256, $valid['json']['ciphertext_sha256']);
        $this->assertSame([], glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: []);

        $human = Artisan::call('audit:backup-verify', ['backup' => $backup->backupId]);
        $this->assertSame(0, $human);
        $this->assertStringContainsString('Sauvegarde Audit vérifiée', Artisan::output());

        $this->fakeStorage->tamperLatest($backup->receiptKey, '{"altéré":true}');
        $failed = $this->runJson('audit:backup-verify', ['backup' => $backup->backupId]);
        $this->assertSame(1, $failed['exit']);
        $this->assertSame('error', $failed['json']['status']);
        $this->assertStringContainsString('Vérification de la sauvegarde Audit échouée', (string) $failed['json']['error']);
        $this->assertSame([], glob($this->backupTempDir.DIRECTORY_SEPARATOR.'verify-*', GLOB_ONLYDIR) ?: []);
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupVerificationFailed
                && $mail->incident->action === 'audit.backup.verify',
        );
    }

    public function test_restore_command_invalid_id_requires_confirmation_then_restores_with_force(): void
    {
        $invalid = $this->runJson('audit:restore', ['backup' => 'pas-un-uuid', '--force' => true]);
        $this->assertSame(2, $invalid['exit']);
        $this->assertSame('error', $invalid['json']['status']);

        $backup = $this->app->make(AuditBackupService::class)->run();
        $unauthorizedConnection = $this->runJson('audit:restore', [
            'backup' => $backup->backupId,
            '--connection' => 'other_empty',
            '--files-dir' => $this->isolatedTarget(),
            '--force' => true,
        ]);
        $this->assertSame(2, $unauthorizedConnection['exit']);
        $this->assertSame('error', $unauthorizedConnection['json']['status']);
        $this->assertStringContainsString('seule la connexion autorisée audit_restore', (string) $unauthorizedConnection['json']['error']);
        $this->assertSame([], $this->fakeRestorer->restored);
        $target = $this->isolatedTarget();

        $this->artisan('audit:restore', [
            'backup' => $backup->backupId,
            '--connection' => 'audit_restore',
            '--files-dir' => $target,
        ])
            ->expectsConfirmation(
                "Confirmer la restauration isolée de la sauvegarde {$backup->backupId} "
                ."vers la connexion audit_restore et le répertoire {$target} ?",
                'no',
            )
            ->expectsOutput('Restauration annulée.')
            ->assertExitCode(1)
            ->run();

        $this->assertSame([], $this->fakeRestorer->restored);
        $this->assertDirectoryDoesNotExist($target);
        Mail::assertNothingSent();

        $forced = $this->runJson('audit:restore', [
            'backup' => $backup->backupId,
            '--connection' => 'audit_restore',
            '--files-dir' => $target,
            '--force' => true,
        ]);
        $this->assertSame(0, $forced['exit']);
        $this->assertSame('success', $forced['json']['status']);
        $this->assertSame($backup->backupId, $forced['json']['backup_id']);
        $this->assertSame('audit_restore', $forced['json']['connection']);
        $this->assertSame($target, $forced['json']['files_directory']);
        $this->assertCount(1, $this->fakeRestorer->restored);
        $this->assertDirectoryExists($target);
        $this->assertDatabaseCount('activity_log', 0);

        $rejectedSecondRun = $this->runJson('audit:restore', [
            'backup' => $backup->backupId,
            '--connection' => 'audit_restore',
            '--files-dir' => $target,
            '--force' => true,
        ]);
        $this->assertSame(1, $rejectedSecondRun['exit']);
        $this->assertSame('error', $rejectedSecondRun['json']['status']);
        $this->assertStringContainsString('n’est pas vide', (string) $rejectedSecondRun['json']['error']);
        $this->assertCount(1, $this->fakeRestorer->restored);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_restore_command_human_success_and_failure_alert(): void
    {
        $backup = $this->app->make(AuditBackupService::class)->run();
        $target = $this->isolatedTarget();

        $exit = Artisan::call('audit:restore', [
            'backup' => $backup->backupId,
            '--connection' => 'audit_restore',
            '--files-dir' => $target,
            '--force' => true,
        ]);
        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('Restauration isolée terminée', $output);
        $this->assertStringContainsString('Connexion cible : audit_restore', $output);

        $this->fakeStorage->tamperLatest($backup->indexKey, '{"altéré":true}');
        $failed = $this->runJson('audit:restore', [
            'backup' => $backup->backupId,
            '--connection' => 'audit_restore',
            '--files-dir' => $this->isolatedTarget(),
            '--force' => true,
        ]);
        $this->assertSame(1, $failed['exit']);
        $this->assertSame('error', $failed['json']['status']);
        $this->assertStringContainsString('Restauration de la sauvegarde Audit échouée', (string) $failed['json']['error']);
        $this->assertDatabaseCount('activity_log', 0);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditBackupRestoreFailed
                && $mail->incident->action === 'audit.restore',
        );
    }
}
