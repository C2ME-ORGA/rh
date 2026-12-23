<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Alerts\AuditAlertMailer;
use App\Shared\Audit\Alerts\AuditAlertRecipientResolver;
use App\Shared\Audit\Data\AuditDiagnosticCheck;
use App\Shared\Audit\Models\AuditActivity;
use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class AuditDiagnosticsService
{
    /**
     * @var list<string>
     */
    private const array EXPECTED_COLUMNS = [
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
    ];

    public function __construct(
        private readonly AuditAlertRecipientResolver $recipients,
        private readonly AuditAlertMailer $mailer,
    ) {}

    /**
     * @return list<AuditDiagnosticCheck>
     */
    public function inspect(): array
    {
        $database = $this->timed(fn (): AuditDiagnosticCheck => $this->checkDatabase());
        $activityLog = $this->timed(
            fn (): AuditDiagnosticCheck => $this->checkActivityLog($database->ok === true),
        );
        $read = $this->timed(
            fn (): AuditDiagnosticCheck => $this->checkAuditRead(
                $database->ok === true,
                $activityLog->ok === true,
            ),
        );

        return [
            $database,
            $activityLog,
            $read,
            $this->timed(fn (): AuditDiagnosticCheck => $this->checkDedupStore()),
            $this->timed(fn (): AuditDiagnosticCheck => $this->checkAlertConfiguration()),
            $this->timed(fn (): AuditDiagnosticCheck => $this->checkAlertMailer()),
            $this->timed(fn (): AuditDiagnosticCheck => $this->checkAlertRecipients()),
        ];
    }

    /**
     * @param  list<AuditDiagnosticCheck>  $checks
     */
    public function overallStatus(array $checks): string
    {
        $byKey = [];

        foreach ($checks as $check) {
            $byKey[$check->key] = $check;
        }

        foreach (['database', 'activity_log', 'audit_read'] as $key) {
            if (($byKey[$key]->ok ?? false) !== true) {
                return 'indisponible';
            }
        }

        foreach ($checks as $check) {
            if ($check->failed()) {
                return 'dégradé';
            }
        }

        return 'opérationnel';
    }

    /**
     * @param  list<AuditDiagnosticCheck>  $checks
     */
    public function hasFailures(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check->failed()) {
                return true;
            }
        }

        return false;
    }

    private function checkDatabase(): AuditDiagnosticCheck
    {
        try {
            DB::connection()->getPdo();

            return new AuditDiagnosticCheck(
                key: 'database',
                label: 'Connexion base de données',
                ok: true,
                required: true,
                summary: 'Connexion établie.',
            );
        } catch (Throwable $exception) {
            return new AuditDiagnosticCheck(
                key: 'database',
                label: 'Connexion base de données',
                ok: false,
                required: true,
                summary: 'Connexion indisponible ('.class_basename($exception).').',
            );
        }
    }

    private function checkActivityLog(bool $databaseAvailable): AuditDiagnosticCheck
    {
        if (! $databaseAvailable) {
            return $this->skipped('activity_log', 'Stockage Audit (activity_log)', 'Non évalué : base indisponible.');
        }

        try {
            if (! Schema::hasTable('activity_log')) {
                return new AuditDiagnosticCheck(
                    key: 'activity_log',
                    label: 'Stockage Audit (activity_log)',
                    ok: false,
                    required: true,
                    summary: 'Table activity_log absente.',
                );
            }

            $columns = Schema::getColumnListing('activity_log');
            $missing = array_values(array_diff(self::EXPECTED_COLUMNS, $columns));

            if ($missing !== []) {
                return new AuditDiagnosticCheck(
                    key: 'activity_log',
                    label: 'Stockage Audit (activity_log)',
                    ok: false,
                    required: true,
                    summary: 'Colonnes manquantes : '.implode(', ', $missing).'.',
                );
            }

            $indexedColumns = [];
            $uniqueColumns = [];

            foreach (Schema::getIndexes('activity_log') as $index) {
                foreach ($index['columns'] as $column) {
                    $indexedColumns[] = $column;

                    if ($index['unique']) {
                        $uniqueColumns[] = $column;
                    }
                }
            }

            if (! in_array('event_uuid', $uniqueColumns, true)) {
                return new AuditDiagnosticCheck(
                    key: 'activity_log',
                    label: 'Stockage Audit (activity_log)',
                    ok: false,
                    required: true,
                    summary: 'Index unique event_uuid manquant.',
                );
            }

            if (! in_array('correlation_id', $indexedColumns, true)) {
                return new AuditDiagnosticCheck(
                    key: 'activity_log',
                    label: 'Stockage Audit (activity_log)',
                    ok: false,
                    required: true,
                    summary: 'Index correlation_id manquant.',
                );
            }

            return new AuditDiagnosticCheck(
                key: 'activity_log',
                label: 'Stockage Audit (activity_log)',
                ok: true,
                required: true,
                summary: 'Table et structure attendues présentes.',
            );
        } catch (Throwable $exception) {
            return new AuditDiagnosticCheck(
                key: 'activity_log',
                label: 'Stockage Audit (activity_log)',
                ok: false,
                required: true,
                summary: 'Vérification impossible ('.class_basename($exception).').',
            );
        }
    }

    private function checkAuditRead(bool $databaseAvailable, bool $activityLogAvailable): AuditDiagnosticCheck
    {
        if (! $databaseAvailable || ! $activityLogAvailable) {
            return $this->skipped('audit_read', 'Lecture des événements Audit', 'Non évaluée : stockage Audit indisponible.');
        }

        try {
            AuditActivity::query()
                ->select('id')
                ->where('log_name', SpatieAuditLogger::LOG_NAME)
                ->limit(1)
                ->get();

            return new AuditDiagnosticCheck(
                key: 'audit_read',
                label: 'Lecture des événements Audit',
                ok: true,
                required: true,
                summary: 'Lecture des événements possible.',
            );
        } catch (Throwable $exception) {
            return new AuditDiagnosticCheck(
                key: 'audit_read',
                label: 'Lecture des événements Audit',
                ok: false,
                required: true,
                summary: 'Lecture impossible ('.class_basename($exception).').',
            );
        }
    }

    private function checkDedupStore(): AuditDiagnosticCheck
    {
        $storeName = trim((string) config('audit.alerts.dedup_store', 'redis'));

        if ($storeName === '') {
            return new AuditDiagnosticCheck(
                key: 'dedup_store',
                label: 'Store de déduplication',
                ok: false,
                required: true,
                summary: 'Store de déduplication non configuré.',
            );
        }

        try {
            $store = Cache::store($storeName);

            if (! $store instanceof CacheRepository) {
                return new AuditDiagnosticCheck(
                    key: 'dedup_store',
                    label: 'Store de déduplication',
                    ok: false,
                    required: true,
                    summary: "Store {$storeName} invalide.",
                );
            }

            $store->get('audit-diagnostics:probe');

            if (! $store->getStore() instanceof LockProvider) {
                return new AuditDiagnosticCheck(
                    key: 'dedup_store',
                    label: 'Store de déduplication',
                    ok: false,
                    required: true,
                    summary: "Store {$storeName} sans support des verrous atomiques.",
                );
            }

            return new AuditDiagnosticCheck(
                key: 'dedup_store',
                label: 'Store de déduplication',
                ok: true,
                required: true,
                summary: "Store {$storeName} disponible (verrous atomiques pris en charge).",
            );
        } catch (Throwable $exception) {
            return new AuditDiagnosticCheck(
                key: 'dedup_store',
                label: 'Store de déduplication',
                ok: false,
                required: true,
                summary: "Store {$storeName} indisponible (".class_basename($exception).').',
            );
        }
    }

    private function checkAlertConfiguration(): AuditDiagnosticCheck
    {
        $issues = [];

        $dedupStore = config('audit.alerts.dedup_store');

        if (! is_string($dedupStore) || trim($dedupStore) === '') {
            $issues[] = 'store de déduplication non configuré';
        }

        $reminderSeconds = config('audit.alerts.reminder_seconds');

        if (! is_int($reminderSeconds) || $reminderSeconds < 60) {
            $issues[] = 'intervalle de rappel inférieur à 60 secondes';
        }

        $fallback = config('audit.alerts.fallback_recipients', []);

        if (is_string($fallback)) {
            $fallback = $fallback === '' ? [] : explode(',', $fallback);
        }

        if (! is_array($fallback)) {
            $issues[] = 'liste de secours invalide';
        } else {
            foreach ($fallback as $email) {
                if (! is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
                    $issues[] = 'adresse de secours invalide';
                    break;
                }
            }
        }

        if ($issues !== []) {
            return new AuditDiagnosticCheck(
                key: 'alert_config',
                label: 'Configuration des alertes',
                ok: false,
                required: true,
                summary: ucfirst(implode(' ; ', $issues)).'.',
            );
        }

        return new AuditDiagnosticCheck(
            key: 'alert_config',
            label: 'Configuration des alertes',
            ok: true,
            required: true,
            summary: 'Configuration des alertes cohérente.',
        );
    }

    private function checkAlertMailer(): AuditDiagnosticCheck
    {
        $configuration = $this->mailer->inspectConfiguration();

        return new AuditDiagnosticCheck(
            key: 'alert_mailer',
            label: 'Configuration du mailer d’alerte',
            ok: $configuration['valid'],
            required: true,
            summary: $configuration['summary'],
        );
    }

    private function checkAlertRecipients(): AuditDiagnosticCheck
    {
        $resolution = $this->recipients->resolveDetails(false);

        if ($resolution['recipients'] === []) {
            return new AuditDiagnosticCheck(
                key: 'alert_recipients',
                label: 'Destinataires des alertes',
                ok: false,
                required: true,
                summary: 'Aucun destinataire technical_admin ou de secours.',
            );
        }

        $source = match ($resolution['source']) {
            'technical_admin' => 'technical_admin',
            'fallback' => 'secours .env',
            default => $resolution['source'],
        };

        return new AuditDiagnosticCheck(
            key: 'alert_recipients',
            label: 'Destinataires des alertes',
            ok: true,
            required: true,
            summary: count($resolution['recipients'])." destinataire(s) — source : {$source}.",
        );
    }

    private function skipped(string $key, string $label, string $summary): AuditDiagnosticCheck
    {
        return new AuditDiagnosticCheck(
            key: $key,
            label: $label,
            ok: null,
            required: true,
            summary: $summary,
        );
    }

    /**
     * @param  Closure(): AuditDiagnosticCheck  $callback
     */
    private function timed(Closure $callback): AuditDiagnosticCheck
    {
        $start = hrtime(true);
        $check = $callback();
        $durationMs = (hrtime(true) - $start) / 1_000_000;

        return new AuditDiagnosticCheck(
            key: $check->key,
            label: $check->label,
            ok: $check->ok,
            required: $check->required,
            summary: $check->summary,
            durationMs: round($durationMs, 2),
        );
    }
}
