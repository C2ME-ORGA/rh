<?php

namespace App\Shared\Notifications\Support;

/**
 * Vérifie que la configuration e-mail permet une distribution réelle.
 *
 * Le contrôle reste statique : il ne teste pas la connexion SMTP et ne
 * remplace jamais la confirmation de livraison du transport.
 */
final class MailChannelInspector
{
    public function isAvailable(): bool
    {
        $defaultMailer = config('mail.default');

        if (! is_string($defaultMailer) || trim($defaultMailer) === '') {
            return false;
        }

        if (! $this->mailerIsAvailable($defaultMailer, [])) {
            return false;
        }

        $fromAddress = config('mail.from.address');

        return is_string($fromAddress)
            && filter_var(trim($fromAddress), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param  list<string>  $visited
     */
    private function mailerIsAvailable(string $name, array $visited): bool
    {
        if ($name === '' || in_array($name, $visited, true)) {
            return false;
        }

        $configuration = config("mail.mailers.{$name}");

        if (! is_array($configuration)) {
            return false;
        }

        $transport = $configuration['transport'] ?? $configuration['driver'] ?? null;

        if (! is_string($transport) || trim($transport) === '') {
            return false;
        }

        return match ($transport) {
            'log', 'null' => false,
            'array' => app()->environment('testing'),
            'smtp' => $this->smtpIsConfigured($configuration),
            'sendmail' => $this->nonEmptyString($configuration['path'] ?? null),
            'ses', 'ses-v2', 'postmark', 'resend', 'mailgun' => true,
            'failover', 'roundrobin' => $this->chainIsAvailable($configuration, [...$visited, $name]),
            default => false,
        };
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    private function smtpIsConfigured(array $configuration): bool
    {
        $host = $configuration['host'] ?? null;

        if (! is_string($host) || trim($host) === '') {
            return false;
        }

        $port = $configuration['port'] ?? null;

        if (is_int($port)) {
            return $port >= 1 && $port <= 65535;
        }

        return is_string($port)
            && ctype_digit($port)
            && (int) $port >= 1
            && (int) $port <= 65535;
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     * @param  list<string>  $visited
     */
    private function chainIsAvailable(array $configuration, array $visited): bool
    {
        $chain = $configuration['mailers'] ?? $configuration['connections'] ?? null;

        if (! is_array($chain) || $chain === []) {
            return false;
        }

        foreach ($chain as $nestedMailer) {
            if (! is_string($nestedMailer) || ! $this->mailerIsAvailable($nestedMailer, $visited)) {
                return false;
            }
        }

        return true;
    }

    private function nonEmptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
