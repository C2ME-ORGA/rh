<?php

namespace App\Shared\Audit\Support;

use App\Shared\Audit\Enums\AuditIncidentCode;

final class AuditIncidentSanitizer
{
    private const int MAX_SUMMARY_LENGTH = 300;

    private const string DEFAULT_ENVIRONMENT = 'unknown';

    /**
     * Assainit un résumé technique sans jamais conserver de données sensibles.
     */
    public static function summary(?string $summary, AuditIncidentCode $code): string
    {
        $default = 'Incident Audit : '.$code->nature().'.';

        if ($summary === null) {
            return $default;
        }

        $value = trim($summary);

        if ($value === '' || preg_match('//u', $value) !== 1) {
            return $default;
        }

        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        $value = trim($value);

        if ($value === '') {
            return $default;
        }

        $replacements = [
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/is' => '[secret masqué]',
            '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\b/' => '[secret masqué]',
            '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i' => '[secret masqué]',
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '[email masqué]',
            '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){2,7}(?:[ ]?[A-Z0-9]{1,4})?\b/i' => '[iban masqué]',
            '/\b[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}(?:[A-Z0-9]{3})?\b/' => '[bic masqué]',
            '/\b(?:password|passwd|pwd|secret|token|api[_-]?key|mot_de_passe|login|username|identifiant)\b\s*[:=]\s*\S+/i' => '[secret masqué]',
            '/\b(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE)\b[^;]*;?/i' => '[requête SQL masquée]',
            '/SQLSTATE\[[^\]]*\][^\r\n]*/i' => '[erreur SQL masquée]',
            '/#\d+\s+[^\r\n]+/' => '[trace masquée]',
            '/\b\d{9,}\b/' => '[numéro masqué]',
            '/\b[A-ZÀ-ÖØ-Ý][a-zà-öø-ÿ]+\s+[A-ZÀ-ÖØ-Ý][a-zà-öø-ÿ]+\b/u' => '[nom masqué]',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        $value = trim($value);

        if ($value === '') {
            return $default;
        }

        if (mb_strlen($value) > self::MAX_SUMMARY_LENGTH) {
            $value = rtrim(mb_substr($value, 0, self::MAX_SUMMARY_LENGTH - 1)).'…';
        }

        return $value;
    }

    public static function action(?string $action): ?string
    {
        if ($action === null) {
            return null;
        }

        $value = strtolower(trim($action));

        if (
            $value === ''
            || strlen($value) > 150
            || preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/', $value) !== 1
        ) {
            return null;
        }

        return $value;
    }

    public static function environment(?string $environment): string
    {
        $value = $environment === null ? (string) config('app.env', self::DEFAULT_ENVIRONMENT) : trim($environment);

        if (
            $value === ''
            || strlen($value) > 64
            || preg_match('/^[A-Za-z0-9._-]+$/', $value) !== 1
        ) {
            return self::DEFAULT_ENVIRONMENT;
        }

        return $value;
    }

    public static function correlationId(?string $correlationId): ?string
    {
        if ($correlationId === null) {
            return null;
        }

        $value = trim($correlationId);

        return AuditUuid::isValid($value) ? $value : null;
    }
}
