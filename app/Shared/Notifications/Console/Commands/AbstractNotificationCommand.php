<?php

namespace App\Shared\Notifications\Console\Commands;

use Illuminate\Console\Command;
use JsonException;

abstract class AbstractNotificationCommand extends Command
{
    protected function ensureCli(bool $json): ?int
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }

        return $this->executionError(
            $json,
            'Cette commande est réservée à l’interface en ligne de commande.',
        );
    }

    /**
     * @return array{valid: bool, limit: int|null}
     */
    protected function parseLimitOption(): array
    {
        $raw = $this->input->getOption('limit');

        if ($raw === null) {
            return ['valid' => true, 'limit' => null];
        }

        if (! is_string($raw) && ! is_int($raw)) {
            return ['valid' => false, 'limit' => null];
        }

        $value = filter_var(
            trim((string) $raw),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if ($value === false) {
            return ['valid' => false, 'limit' => null];
        }

        return ['valid' => true, 'limit' => (int) $value];
    }

    protected function executionError(bool $json, string $message, int $exitCode = self::FAILURE): int
    {
        if ($json) {
            $this->writeJson([
                'status' => 'error',
                'error' => $message,
            ]);
        } else {
            $this->error($message);
        }

        return $exitCode;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function writeJson(array $payload): bool
    {
        try {
            $encoded = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException) {
            $this->output->writeln('{"status":"error","error":"Sérialisation JSON impossible."}');

            return false;
        }

        $this->output->writeln($encoded);

        return true;
    }
}
