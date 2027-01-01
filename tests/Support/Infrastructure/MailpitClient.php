<?php

namespace Tests\Support\Infrastructure;

use JsonException;
use RuntimeException;

final readonly class MailpitClient
{
    public function __construct(
        private string $baseUrl = '',
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(InfrastructureEnvironment::mailpitHttpUrl());
    }

    /**
     * @return array<string, mixed>
     */
    public function info(): array
    {
        return $this->request('GET', '/api/v1/info');
    }

    public function clear(): void
    {
        $this->request('DELETE', '/api/v1/messages');
    }

    /**
     * @return array<string, mixed>
     */
    public function messages(): array
    {
        return $this->request('GET', '/api/v1/messages');
    }

    public function count(): int
    {
        $response = $this->messages();

        return (int) ($response['total'] ?? $response['messages_count'] ?? 0);
    }

    public function smtpAcceptedCount(): int
    {
        $stats = $this->info()['RuntimeStats'] ?? [];
        $value = is_array($stats) ? ($stats['SMTPAccepted'] ?? 0) : 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    public function smtpRejectedCount(): int
    {
        $stats = $this->info()['RuntimeStats'] ?? [];
        $value = is_array($stats) ? ($stats['SMTPRejected'] ?? 0) : 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    public function waitForSmtpAcceptedCount(
        int $baselineAccepted,
        int $expectedDelta,
        float $timeoutSeconds = 15.0,
    ): void {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if ($this->smtpAcceptedCount() - $baselineAccepted >= $expectedDelta) {
                return;
            }

            usleep(100_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException(sprintf(
            'Mailpit n’a accepté que %d message(s) supplémentaire(s) au lieu de %d attendu(s).',
            $this->smtpAcceptedCount() - $baselineAccepted,
            $expectedDelta,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messageSummaries(): array
    {
        $response = $this->messages();
        $messages = $response['messages'] ?? [];

        return is_array($messages) ? array_values($messages) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function message(string $id): array
    {
        return $this->request('GET', '/api/v1/message/'.rawurlencode($id));
    }

    public function waitForCount(int $expected, float $timeoutSeconds = 5.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if ($this->count() >= $expected) {
                return;
            }

            usleep(100_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException(sprintf(
            'Mailpit n’a reçu que %d message(s) au lieu de %d attendu(s).',
            $this->count(),
            $expected,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $method, string $path): array
    {
        $url = rtrim($this->baseUrl, '/').$path;
        $handle = curl_init($url);

        if ($handle === false) {
            throw new RuntimeException('Initialisation HTTP Mailpit impossible.');
        }

        try {
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);

            $body = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_error($handle);

            if (! is_string($body)) {
                throw new RuntimeException('Requête HTTP Mailpit échouée.');
            }

            if ($status < 200 || $status >= 300) {
                throw new RuntimeException(sprintf('Mailpit a retourné le statut HTTP %d.', $status));
            }

            if ($method === 'DELETE') {
                return [];
            }

            try {
                $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RuntimeException('Réponse JSON Mailpit invalide.');
            }

            if (! is_array($decoded)) {
                throw new RuntimeException('Réponse Mailpit inattendue.');
            }

            return $decoded;
        } finally {
            curl_close($handle);
        }
    }
}
