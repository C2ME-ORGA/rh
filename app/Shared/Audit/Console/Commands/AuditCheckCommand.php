<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Services\AuditDiagnosticsService;
use Illuminate\Console\Command;
use Throwable;

final class AuditCheckCommand extends Command
{
    protected $signature = 'audit:check';

    protected $description = 'Effectue les contrôles techniques détaillés du système Audit';

    public function handle(AuditDiagnosticsService $diagnostics): int
    {
        try {
            $checks = $diagnostics->inspect();
        } catch (Throwable $exception) {
            $this->error('Contrôles Audit impossibles ('.class_basename($exception).').');

            return 2;
        }

        $rows = [];

        $passed = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($checks as $check) {
            $rows[] = [
                $check->label,
                $check->statusLabel(),
                $check->summary,
            ];

            if ($check->ok === true) {
                $passed++;
            } elseif ($check->ok === false) {
                $failed++;
            } else {
                $skipped++;
            }
        }

        $this->table(['Contrôle', 'Statut', 'Détail'], $rows);
        $this->line("Contrôles : {$passed} OK, {$failed} échec(s), {$skipped} non évalué(s).");

        return $diagnostics->hasFailures($checks)
            ? self::FAILURE
            : self::SUCCESS;
    }
}
