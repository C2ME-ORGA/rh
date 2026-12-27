<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Services\AuditPostDeployService;
use Illuminate\Console\Command;
use JsonException;
use Throwable;

final class AuditPostDeployCommand extends Command
{
    protected $signature = 'audit:post-deploy
                            {--json : Produit une sortie JSON exploitable par un script}
                            {--strict : Traite les avertissements facultatifs comme des échecs}
                            {--health-url= : URL complète du contrôle de santé HTTP}';

    protected $description = 'Effectue les contrôles non destructifs après un déploiement';

    public function handle(AuditPostDeployService $service): int
    {
        $json = (bool) $this->option('json');
        $strict = (bool) $this->option('strict');
        $healthUrlOption = $this->option('health-url');
        $healthUrl = null;

        if ($healthUrlOption !== null) {
            if (trim($healthUrlOption) === '') {
                return $this->executionError($json, 'Option --health-url invalide.');
            }

            $healthUrl = trim($healthUrlOption);

            if (! $this->isHttpUrl($healthUrl)) {
                return $this->executionError($json, 'Option --health-url invalide.');
            }
        }

        try {
            $report = $service->run($strict, $healthUrl);
        } catch (Throwable $exception) {
            return $this->executionError(
                $json,
                'Erreur d’exécution du contrôle post-déploiement ('.class_basename($exception).').',
            );
        }

        if ($json) {
            try {
                $payload = json_encode(
                    $report->toArray(),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
            } catch (JsonException) {
                return $this->writeJsonError('Sérialisation JSON impossible.');
            }

            $this->output->writeln($payload);

            return $report->exitCode();
        }

        $rows = [];

        foreach ($report->checks as $check) {
            $rows[] = [
                $check->id,
                $check->category,
                $check->status->value,
                $check->required ? 'oui' : 'non',
                $check->durationMs === null ? '—' : number_format($check->durationMs, 2, '.', ''),
                $check->summary,
            ];
        }

        $this->table(
            ['ID', 'Catégorie', 'Statut', 'Obligatoire', 'Durée (ms)', 'Résumé'],
            $rows,
        );
        $this->line("Statut général : {$report->status}");

        return $report->exitCode();
    }

    private function executionError(bool $json, string $message): int
    {
        if ($json) {
            return $this->writeJsonError($message);
        }

        $this->error($message);

        return 2;
    }

    private function writeJsonError(string $message): int
    {
        $payload = json_encode(
            [
                'status' => 'error',
                'error' => $message,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $this->output->writeln($payload === false ? '{"status":"error"}' : $payload);

        return 2;
    }

    private function isHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
    }
}
