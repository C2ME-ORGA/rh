<?php

namespace App\Shared\Audit\Support;

use InvalidArgumentException;
use JsonException;

final class AuditMetadata
{
    private const string KEY_PATTERN = '/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*$/';

    private const int MAX_KEY_LENGTH = 100;

    private const int MAX_STRING_LENGTH = 255; // octets mesurés par strlen()

    public const int MAX_PROPERTIES = 20;

    public const int MAX_TOTAL_SIZE = 2048;

    /**
     * Liste blanche stricte et centralisée des métadonnées Audit autorisées.
     * Toute nouvelle clé exige une modification explicite du domaine Audit et
     * une mise à jour de docs/audit.md.
     *
     * @var list<string>
     */
    public const array ALLOWED_KEYS = [
        'source',
        'operation',
        'document_type',
    ];

    /**
     * Keys written by the audit logger or representing normalized event
     * fields. They are reserved for the normalized envelope.
     *
     * @var list<string>
     */
    public const array RESERVED_KEYS = [
        'action',
        'actor_type',
        'actor_id',
        'subject_type',
        'subject_id',
        'outcome',
        'failure_reason',
        'ip_address',
        'correlation_id',
        'event_uuid',
        'occurred_at',
        'id',
        'log_name',
        'description',
        'event',
        'causer_type',
        'causer_id',
        'attribute_changes',
        'properties',
        'created_at',
        'updated_at',
    ];

    /**
     * Fragments rejected to prevent accidental persistence of sensitive data
     * or old/new resource values in free-form metadata keys.
     *
     * @var list<string>
     */
    private const array FORBIDDEN_KEY_FRAGMENTS = [
        'password',
        'passwd',
        'passphrase',
        'pass',
        'pwd',
        'mot_de_passe',
        'secret',
        'token',
        'credential',
        'cookie',
        'session',
        'authorization',
        'authentication',
        'bearer',
        'jwt',
        'oauth',
        'otp',
        'pin',
        'api_key',
        'apikey',
        'private_key',
        'signature',
        'certificate',
        'credit',
        'card',
        'cvv',
        'cvc',
        'ssn',
        'social_security',
        'old',
        'new',
        'changes',
        'attribute_changes',
        'attributes',
        'diff',
        'content',
        'document',
        'iban',
        'bic',
        'bank',
        'nir',
        'salary',
        'salaire',
        'remuneration',
        'medical',
        'sante',
        'email',
        'phone',
        'telephone',
        'login',
        'username',
        'address',
        'adresse',
        'birth',
        'naissance',
    ];

    /**
     * Motifs de valeurs manifestement sensibles. Refusés même sur une clé
     * autorisée afin qu'aucune donnée métier confidentielle ne fuie dans le
     * journal Audit.
     *
     * @var list<string>
     */
    private const array FORBIDDEN_VALUE_PATTERNS = [
        '/\b(?:password|passwd|pwd|secret|token|api[_-]?key|bearer|authorization|mot_de_passe)\b\s*[:=]/i',
        '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i',
        '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\b/',
        '/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/',
        '/\b(?:\d[ -]*?){13,19}\b/',
        '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    ];

    /**
     * Valide strictement les métadonnées et refuse explicitement toute clé ou
     * valeur non conforme. Aucune suppression silencieuse n'est effectuée.
     *
     * @param  array<mixed>  $properties
     * @return array<string, scalar|null>
     */
    public static function sanitize(array $properties): array
    {
        if (count($properties) > self::MAX_PROPERTIES) {
            throw new InvalidArgumentException(
                'Le nombre de métadonnées Audit ne peut pas dépasser '.self::MAX_PROPERTIES.'.',
            );
        }

        $sanitized = [];

        foreach ($properties as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Les clés de métadonnées Audit doivent être des chaînes.');
            }

            self::assertAllowedKey($key);
            self::assertAllowedValue($key, $value);

            $sanitized[$key] = $value;
        }

        self::assertTotalSize($sanitized);

        return $sanitized;
    }

    private static function assertAllowedKey(string $key): void
    {
        if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException("Clé de métadonnée Audit invalide : {$key}.");
        }

        if (in_array($key, self::RESERVED_KEYS, true)) {
            throw new InvalidArgumentException("La clé de métadonnée Audit {$key} est réservée.");
        }

        if (in_array($key, self::ALLOWED_KEYS, true)) {
            return;
        }

        foreach (self::FORBIDDEN_KEY_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                throw new InvalidArgumentException(
                    "La clé de métadonnée Audit {$key} est interdite pour des raisons de sécurité.",
                );
            }
        }

        throw new InvalidArgumentException(
            "La clé de métadonnée Audit {$key} n'est pas autorisée. Clés autorisées : "
            .implode(', ', self::ALLOWED_KEYS).'.',
        );
    }

    private static function assertAllowedValue(string $key, mixed $value): void
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException(
                    "La métadonnée Audit {$key} doit être un nombre fini (NaN et INF interdits).",
                );
            }

            return;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException(
                "La métadonnée Audit {$key} doit être un scalaire ou null.",
            );
        }

        if (strlen($value) > self::MAX_STRING_LENGTH) {
            throw new InvalidArgumentException(
                "La métadonnée Audit {$key} dépasse la longueur autorisée de ".self::MAX_STRING_LENGTH.' octets.',
            );
        }

        if (preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException(
                "La métadonnée Audit {$key} doit être une chaîne UTF-8 valide encodable en JSON.",
            );
        }

        if (
            preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1
        ) {
            throw new InvalidArgumentException(
                "La métadonnée Audit {$key} contient des caractères de contrôle interdits.",
            );
        }

        foreach (self::FORBIDDEN_VALUE_PATTERNS as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                throw new InvalidArgumentException(
                    "La métadonnée Audit {$key} semble contenir une donnée sensible interdite.",
                );
            }
        }
    }

    /**
     * @param  array<string, scalar|null>  $properties
     */
    private static function assertTotalSize(array $properties): void
    {
        try {
            $encoded = json_encode(
                $properties,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Les métadonnées Audit ne peuvent pas être encodées en JSON valide.',
                previous: $exception,
            );
        }

        if (strlen($encoded) > self::MAX_TOTAL_SIZE) {
            throw new InvalidArgumentException(
                'La taille totale des métadonnées Audit ne peut pas dépasser '.self::MAX_TOTAL_SIZE.' octets.',
            );
        }
    }
}
