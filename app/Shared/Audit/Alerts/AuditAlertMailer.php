<?php

namespace App\Shared\Audit\Alerts;

use App\Shared\Audit\Data\AuditIncident;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

final class AuditAlertMailer
{
    /**
     * @return array{valid: bool, summary: string}
     */
    public function inspectConfiguration(): array
    {
        $mailer = trim((string) config('audit.alerts.mailer', 'smtp'));

        if ($mailer === '' || $mailer === 'log') {
            return [
                'valid' => false,
                'summary' => 'Mailer d’alerte invalide : le transport log est interdit.',
            ];
        }

        $configuration = $this->inspectMailer($mailer, []);

        if (! $configuration['valid']) {
            return $configuration;
        }

        $from = config('mail.from.address');

        if (! is_string($from) || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            return [
                'valid' => false,
                'summary' => 'Configuration SMTP incomplète : adresse d’expédition invalide.',
            ];
        }

        return $configuration;
    }

    /**
     * @param  list<string>  $visited
     * @return array{valid: bool, summary: string}
     */
    private function inspectMailer(string $mailer, array $visited): array
    {
        if (in_array($mailer, $visited, true)) {
            return [
                'valid' => false,
                'summary' => 'Configuration du mailer d’alerte cyclique.',
            ];
        }

        $config = config("mail.mailers.{$mailer}");

        if (! is_array($config)) {
            return [
                'valid' => false,
                'summary' => "Mailer d’alerte {$mailer} non configuré.",
            ];
        }

        $transport = $config['transport'] ?? $config['driver'] ?? null;

        if (! is_string($transport) || $transport === 'log') {
            return [
                'valid' => false,
                'summary' => "Transport invalide pour le mailer d’alerte {$mailer}.",
            ];
        }

        if ($transport === 'array') {
            if (! app()->environment('testing')) {
                return [
                    'valid' => false,
                    'summary' => 'Le transport array ne peut pas être utilisé hors tests pour les alertes Audit.',
                ];
            }

            return [
                'valid' => true,
                'summary' => "Mailer {$mailer} (transport array) configuré ; connexion non testée.",
            ];
        }

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $chain = $config['mailers'] ?? null;

            if (! is_array($chain) || $chain === []) {
                return [
                    'valid' => false,
                    'summary' => "Chaîne {$transport} sans mailer pour le mailer d’alerte.",
                ];
            }

            $nextVisited = [...$visited, $mailer];

            foreach ($chain as $nestedMailer) {
                if (! is_string($nestedMailer) || trim($nestedMailer) === '') {
                    return [
                        'valid' => false,
                        'summary' => "Chaîne {$transport} invalide pour le mailer d’alerte.",
                    ];
                }

                $nested = $this->inspectMailer($nestedMailer, $nextVisited);

                if (! $nested['valid']) {
                    return [
                        'valid' => false,
                        'summary' => "Chaîne {$transport} non livrante pour le mailer d’alerte.",
                    ];
                }
            }

            return [
                'valid' => true,
                'summary' => "Mailer {$mailer} (transport {$transport}) configuré avec une chaîne livrante ; connexion non testée.",
            ];
        }

        if ($transport === 'smtp') {
            $host = $config['host'] ?? null;
            $port = $config['port'] ?? null;

            if (! is_string($host) || trim($host) === '') {
                return [
                    'valid' => false,
                    'summary' => 'Configuration SMTP incomplète : hôte absent.',
                ];
            }

            $validPort = (is_int($port) && $port >= 1 && $port <= 65535)
                || (is_string($port) && ctype_digit($port) && (int) $port >= 1 && (int) $port <= 65535);

            if (! $validPort) {
                return [
                    'valid' => false,
                    'summary' => 'Configuration SMTP incomplète : port invalide.',
                ];
            }
        }

        return [
            'valid' => true,
            'summary' => "Mailer {$mailer} (transport {$transport}) configuré ; connexion non testée.",
        ];
    }

    public function assertDeliverable(): void
    {
        $configuration = $this->inspectConfiguration();

        if (! $configuration['valid']) {
            throw new RuntimeException($configuration['summary']);
        }
    }

    public function send(AuditIncident $incident, string $recipient): void
    {
        $this->assertDeliverable();

        $mailer = (string) config('audit.alerts.mailer', 'smtp');

        Mail::mailer($mailer)
            ->to($recipient)
            ->send(new AuditIncidentNotification($incident));
    }
}
