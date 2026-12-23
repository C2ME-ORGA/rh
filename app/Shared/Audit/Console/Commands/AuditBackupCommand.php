<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Backup\BackupFailureMessage;
use App\Shared\Audit\Services\AuditBackupService;
use Illuminate\Console\Command;
use JsonException;
use Throwable;

final class AuditBackupCommand extends Command
{
    protected $signature = 'audit:backup
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Exécute une sauvegarde complète chiffrée, vérifiée et signée vers OVHcloud S3';

    public function handle(AuditBackupService $service): int
    {
        $json = (bool) $this->option('json');

        try {
            $result = $service->run();
        } catch (Throwable $exception) {
            return $this->errorOutput(
                $json,
                'Échec de la sauvegarde Audit : '.BackupFailureMessage::reason($exception),
            );
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                ...$result->toArray(),
            ]);
        }

        $this->info("Sauvegarde Audit terminée : {$result->backupId}");
        $this->line("État : {$result->state}");
        $this->line("Environnement : {$result->environment}");
        $this->line("Base de données : {$result->databaseDriver} / {$result->databaseName}");
        $this->line("Fichiers métier : {$result->filesCount}");
        $this->line("Taille chiffrée : {$result->ciphertextSize} octets");
        $this->line("Empreinte chiffrée : {$result->ciphertextSha256}");
        $this->line("Objet S3 : {$result->objectKey} (version {$result->objectVersionId})");
        $this->line("Reçu signé : {$result->receiptKey}");
        $this->line("Index signé : {$result->indexKey}");

        if ($result->coherenceLimits !== []) {
            $this->warn('Limites de cohérence à vérifier en exploitation :');

            foreach ($result->coherenceLimits as $limit) {
                $this->line(' - '.$limit);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeJson(array $payload): int
    {
        try {
            $encoded = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException) {
            $this->output->writeln('{"status":"error","error":"Sérialisation JSON impossible."}');

            return 2;
        }

        $this->output->writeln($encoded);

        return self::SUCCESS;
    }

    private function errorOutput(bool $json, string $message): int
    {
        if ($json) {
            $encoded = json_encode(
                [
                    'status' => 'error',
                    'error' => $message,
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            $this->output->writeln($encoded === false ? '{"status":"error"}' : $encoded);
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
