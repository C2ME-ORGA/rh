<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Contracts\AuditPostDeployFilamentInspector;
use App\Shared\Audit\Data\AuditDiagnosticCheck;
use App\Shared\Audit\Data\AuditPostDeployReport;
use App\Shared\Audit\Data\AuditPostDeployResult;
use App\Shared\Audit\Enums\AuditPostDeployStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class AuditPostDeployService
{
    public function __construct(
        private readonly AuditDiagnosticsService $diagnostics,
        private readonly AuditPostDeployFilamentInspector $filament,
    ) {}

    public function run(bool $strict = false, ?string $healthUrl = null): AuditPostDeployReport
    {
        $diagnostics = [];

        foreach ($this->diagnostics->inspect() as $check) {
            $diagnostics[$check->key] = $check;
        }

        $databaseOk = isset($diagnostics['database']) && $diagnostics['database']->ok === true;

        $checks = [
            $this->measured('application', 'application', true, fn (): AuditPostDeployResult => $this->checkApplication()),
            $this->measured('environment', 'application', true, fn (): AuditPostDeployResult => $this->checkEnvironment()),
            $this->measured('configuration', 'application', true, fn (): AuditPostDeployResult => $this->checkConfiguration()),
            $this->measured('http_health', 'application', false, fn (): AuditPostDeployResult => $this->checkHttpHealth($healthUrl)),
            $this->measured('maintenance_mode', 'application', true, fn (): AuditPostDeployResult => $this->checkMaintenanceMode()),
        ];

        foreach (['database', 'activity_log', 'audit_read'] as $key) {
            if (isset($diagnostics[$key])) {
                $checks[] = $this->fromDiagnostic($diagnostics[$key], 'database', true);

                if ($key === 'activity_log') {
                    $checks[] = $this->measured(
                        'migrations',
                        'database',
                        true,
                        fn (): AuditPostDeployResult => $this->checkMigrations($databaseOk),
                    );
                }
            }
        }

        if (isset($diagnostics['dedup_store'])) {
            $checks[] = $this->fromDiagnostic($diagnostics['dedup_store'], 'redis', true);
        }

        foreach (['alert_config', 'alert_mailer', 'alert_recipients'] as $key) {
            if (isset($diagnostics[$key])) {
                $checks[] = $this->fromDiagnostic($diagnostics[$key], 'alerts', true);
            }
        }

        $checks = [
            ...$checks,
            ...$this->filament->inspect(),
            $this->measured('queue_connection', 'queue', false, fn (): AuditPostDeployResult => $this->checkQueue()),
        ];

        return new AuditPostDeployReport(
            status: $this->overallStatus($checks, $strict),
            strict: $strict,
            generatedAt: CarbonImmutable::now(),
            checks: $checks,
        );
    }

    private function checkApplication(): AuditPostDeployResult
    {
        $requiredBindings = ['config', 'db', 'cache', 'queue', 'mail.manager'];
        $missing = [];

        foreach ($requiredBindings as $binding) {
            if (! app()->bound($binding)) {
                $missing[] = $binding;
            }
        }

        if ($missing !== []) {
            return $this->result(
                'application',
                'application',
                AuditPostDeployStatus::Failed,
                true,
                'Initialisation applicative incomplète : '.implode(', ', $missing).'.',
            );
        }

        return $this->result(
            'application',
            'application',
            AuditPostDeployStatus::Passed,
            true,
            'Application Laravel initialisée.',
        );
    }

    private function checkEnvironment(): AuditPostDeployResult
    {
        $runtime = app()->environment();
        $configured = config('app.env');
        $key = config('app.key');

        if (
            ! is_string($configured)
            || $configured === ''
            || $runtime === ''
            || $runtime !== $configured
        ) {
            return $this->result(
                'environment',
                'application',
                AuditPostDeployStatus::Failed,
                true,
                'Environnement applicatif incohérent avec la configuration.',
            );
        }

        if (! is_string($key) || trim($key) === '') {
            return $this->result(
                'environment',
                'application',
                AuditPostDeployStatus::Failed,
                true,
                'Clé applicative absente.',
            );
        }

        return $this->result(
            'environment',
            'application',
            AuditPostDeployStatus::Passed,
            true,
            "Environnement {$runtime} cohérent.",
        );
    }

    private function checkConfiguration(): AuditPostDeployResult
    {
        if (! app()->bound('config')) {
            return $this->result(
                'configuration',
                'application',
                AuditPostDeployStatus::Failed,
                true,
                'Configuration applicative non chargée.',
            );
        }

        $requiredKeys = [
            'app.name',
            'app.env',
            'database.default',
            'cache.default',
            'queue.default',
            'audit.alerts.dedup_store',
            'audit.alerts.mailer',
        ];
        $missing = [];

        foreach ($requiredKeys as $key) {
            $value = config($key);

            if (! is_string($value) || trim($value) === '') {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            return $this->result(
                'configuration',
                'application',
                AuditPostDeployStatus::Failed,
                true,
                'Configuration incomplète : '.implode(', ', $missing).'.',
            );
        }

        return $this->result(
            'configuration',
            'application',
            AuditPostDeployStatus::Passed,
            true,
            'Configuration applicative chargée.',
        );
    }

    private function checkHttpHealth(?string $healthUrl): AuditPostDeployResult
    {
        if ($healthUrl !== null) {
            if (! $this->isHttpUrl($healthUrl)) {
                return $this->result(
                    'http_health',
                    'application',
                    AuditPostDeployStatus::Skipped,
                    false,
                    'Contrôle non applicable : URL de santé invalide.',
                );
            }

            $url = $healthUrl;
        } else {
            $baseUrl = config('app.url');

            if (! is_string($baseUrl) || ! $this->isHttpUrl($baseUrl)) {
                return $this->result(
                    'http_health',
                    'application',
                    AuditPostDeployStatus::Skipped,
                    false,
                    'Contrôle non applicable : URL d’application absente ou invalide.',
                );
            }

            $url = rtrim($baseUrl, '/').'/up';
        }

        try {
            $response = Http::timeout(2)->connectTimeout(1)->get($url);
            $status = $response->status();

            if ($status >= 200 && $status < 300) {
                return $this->result(
                    'http_health',
                    'application',
                    AuditPostDeployStatus::Passed,
                    false,
                    "Endpoint /up accessible (HTTP {$status}).",
                );
            }

            return $this->result(
                'http_health',
                'application',
                AuditPostDeployStatus::Failed,
                false,
                "Endpoint /up en erreur (HTTP {$status}).",
            );
        } catch (Throwable $exception) {
            return $this->result(
                'http_health',
                'application',
                AuditPostDeployStatus::Skipped,
                false,
                'Contrôle non applicable : serveur HTTP non accessible depuis le contexte d’exécution ('.class_basename($exception).').',
            );
        }
    }

    private function checkMaintenanceMode(): AuditPostDeployResult
    {
        try {
            if (app()->isDownForMaintenance()) {
                return $this->result(
                    'maintenance_mode',
                    'application',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Mode maintenance actif.',
                );
            }

            return $this->result(
                'maintenance_mode',
                'application',
                AuditPostDeployStatus::Passed,
                true,
                'Mode maintenance désactivé.',
            );
        } catch (Throwable $exception) {
            return $this->result(
                'maintenance_mode',
                'application',
                AuditPostDeployStatus::Failed,
                true,
                'Vérification du mode maintenance impossible ('.class_basename($exception).').',
            );
        }
    }

    private function checkMigrations(bool $databaseAvailable): AuditPostDeployResult
    {
        if (! $databaseAvailable) {
            return $this->result(
                'migrations',
                'database',
                AuditPostDeployStatus::Skipped,
                true,
                'Non évaluée : base indisponible.',
            );
        }

        try {
            $migrator = app(Migrator::class);
            $paths = array_values(array_unique(array_merge(
                $migrator->paths(),
                [database_path('migrations')],
            )));

            $files = $migrator->getMigrationFiles($paths);
            $ran = $migrator->getRepository()->getRan();
            $pending = array_values(array_diff(array_keys($files), $ran));

            if ($pending !== []) {
                $shown = array_slice($pending, 0, 5);
                $suffix = count($pending) > 5 ? '…' : '';

                return $this->result(
                    'migrations',
                    'database',
                    AuditPostDeployStatus::Failed,
                    true,
                    count($pending).' migration(s) non appliquée(s) : '.implode(', ', $shown).$suffix,
                );
            }

            return $this->result(
                'migrations',
                'database',
                AuditPostDeployStatus::Passed,
                true,
                count($files).' migration(s) nécessaire(s) appliquée(s).',
            );
        } catch (Throwable $exception) {
            return $this->result(
                'migrations',
                'database',
                AuditPostDeployStatus::Failed,
                true,
                'Vérification des migrations impossible ('.class_basename($exception).').',
            );
        }
    }

    private function checkQueue(): AuditPostDeployResult
    {
        $name = config('queue.default');

        if (! is_string($name) || trim($name) === '') {
            return $this->result(
                'queue_connection',
                'queue',
                AuditPostDeployStatus::Warning,
                false,
                'Aucune connexion de file d’attente configurée.',
            );
        }

        $config = config("queue.connections.{$name}");

        if (! is_array($config)) {
            return $this->result(
                'queue_connection',
                'queue',
                AuditPostDeployStatus::Warning,
                false,
                "Connexion de file d’attente {$name} non configurée.",
            );
        }

        $driver = $config['driver'] ?? null;

        if (! is_string($driver) || trim($driver) === '') {
            return $this->result(
                'queue_connection',
                'queue',
                AuditPostDeployStatus::Warning,
                false,
                "Driver de file d’attente absent pour {$name}.",
            );
        }

        if (in_array($driver, ['sync', 'deferred', 'background', 'null'], true)) {
            return $this->result(
                'queue_connection',
                'queue',
                AuditPostDeployStatus::Passed,
                false,
                "File d’attente {$name} ({$driver}) configurée ; présence des workers non vérifiée depuis l’application.",
            );
        }

        $queueName = $config['queue'] ?? null;

        try {
            Queue::connection($name)->size(is_string($queueName) ? $queueName : null);

            return $this->result(
                'queue_connection',
                'queue',
                AuditPostDeployStatus::Passed,
                false,
                "Connexion au backend de file {$name} ({$driver}) disponible ; présence des workers non vérifiée depuis l’application.",
            );
        } catch (Throwable $exception) {
            return $this->result(
                'queue_connection',
                'queue',
                AuditPostDeployStatus::Warning,
                false,
                "Backend de file {$name} ({$driver}) indisponible (".class_basename($exception).').',
            );
        }
    }

    private function fromDiagnostic(
        AuditDiagnosticCheck $check,
        string $category,
        bool $required,
    ): AuditPostDeployResult {
        $status = match ($check->ok) {
            true => AuditPostDeployStatus::Passed,
            false => AuditPostDeployStatus::Failed,
            null => AuditPostDeployStatus::Skipped,
        };

        return new AuditPostDeployResult(
            id: $check->key,
            category: $category,
            status: $status,
            required: $required,
            summary: $check->summary,
            durationMs: $check->durationMs,
        );
    }

    /**
     * @param  callable(): AuditPostDeployResult  $callback
     */
    private function measured(
        string $id,
        string $category,
        bool $required,
        callable $callback,
    ): AuditPostDeployResult {
        $start = hrtime(true);
        $result = $callback();
        $durationMs = (hrtime(true) - $start) / 1_000_000;

        return new AuditPostDeployResult(
            id: $id,
            category: $category,
            status: $result->status,
            required: $required,
            summary: $result->summary,
            durationMs: round($durationMs, 2),
        );
    }

    private function isHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
    }

    /**
     * @param  list<AuditPostDeployResult>  $checks
     */
    private function overallStatus(array $checks, bool $strict): string
    {
        $failed = false;
        $degraded = false;

        foreach ($checks as $check) {
            if ($check->required) {
                if ($check->status === AuditPostDeployStatus::Failed) {
                    $failed = true;
                } elseif ($check->status !== AuditPostDeployStatus::Passed) {
                    $degraded = true;
                }

                continue;
            }

            if ($check->status === AuditPostDeployStatus::Passed) {
                continue;
            }

            if (
                $strict
                && in_array($check->status, [AuditPostDeployStatus::Warning, AuditPostDeployStatus::Failed], true)
            ) {
                $failed = true;
            } else {
                $degraded = true;
            }
        }

        return $failed ? 'failed' : ($degraded ? 'degraded' : 'healthy');
    }

    private function result(
        string $id,
        string $category,
        AuditPostDeployStatus $status,
        bool $required,
        string $summary,
    ): AuditPostDeployResult {
        return new AuditPostDeployResult(
            id: $id,
            category: $category,
            status: $status,
            required: $required,
            summary: $summary,
        );
    }
}
