<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Support\AuditMetadata;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class AuditMetadataTest extends TestCase
{
    public function test_only_explicit_whitelisted_keys_are_accepted(): void
    {
        $this->assertSame(
            ['source', 'operation', 'document_type'],
            AuditMetadata::ALLOWED_KEYS,
        );

        $properties = [
            'source' => 'api',
            'operation' => 'create',
            'document_type' => 'contract',
        ];

        $this->assertSame($properties, AuditMetadata::sanitize($properties));
    }

    public function test_unknown_keys_are_rejected_explicitly(): void
    {
        foreach (['unknown_field', 'custom', 'employee_status', 'note', 'context'] as $key) {
            try {
                AuditMetadata::sanitize([$key => 'value']);

                $this->fail("La clé non autorisée {$key} doit être refusée.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('n\'est pas autorisée', $exception->getMessage());
            }
        }
    }

    public function test_all_reserved_event_and_storage_keys_are_rejected(): void
    {
        foreach (AuditMetadata::RESERVED_KEYS as $key) {
            try {
                AuditMetadata::sanitize([$key => 'value']);

                $this->fail("La clé réservée {$key} doit être refusée.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('réservée', $exception->getMessage());
            }
        }

        $this->assertCount(21, AuditMetadata::RESERVED_KEYS);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sensitiveKeyProvider(): array
    {
        return [
            'mot de passe' => ['password'],
            'variante mot de passe' => ['passwd'],
            'phrase secrète' => ['passphrase'],
            'pass' => ['pass'],
            'pwd' => ['pwd'],
            'mot de passe français' => ['mot_de_passe'],
            'secret' => ['client_secret'],
            'token' => ['access_token'],
            'credential' => ['credential_id'],
            'cookie' => ['cookie_value'],
            'session' => ['session_data'],
            'authorization' => ['authorization_header'],
            'authentication' => ['authentication_result'],
            'bearer' => ['bearer_value'],
            'jwt' => ['jwt_payload'],
            'oauth' => ['oauth_code'],
            'otp' => ['otp_code'],
            'pin' => ['pin_code'],
            'api key' => ['api_key'],
            'api key collé' => ['apikey'],
            'private key' => ['private_key'],
            'signature' => ['signature'],
            'certificate' => ['certificate'],
            'carte bancaire' => ['credit_card'],
            'numéro de carte' => ['card_number'],
            'cvv' => ['cvv'],
            'cvc' => ['cvc'],
            'ssn' => ['ssn'],
            'sécurité sociale' => ['social_security'],
            'iban' => ['iban'],
            'bic' => ['bic'],
            'banque' => ['bank_account'],
            'nir' => ['nir'],
            'salaire' => ['salary'],
            'rémunération' => ['remuneration'],
            'donnée médicale' => ['medical_record'],
            'santé' => ['sante'],
            'email' => ['email'],
            'téléphone' => ['phone'],
            'login' => ['login'],
            'identifiant' => ['username'],
            'adresse' => ['address'],
            'naissance' => ['birth_date'],
            'ancienne valeur' => ['old_email'],
            'nouvelle valeur' => ['new_email'],
            'changes' => ['changes'],
            'attribute_changes' => ['attribute_changes'],
            'attributes' => ['attributes'],
            'diff' => ['diff'],
            'contenu document' => ['document_content'],
            'contenu' => ['content'],
        ];
    }

    #[DataProvider('sensitiveKeyProvider')]
    public function test_sensitive_keys_are_rejected(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        AuditMetadata::sanitize([$key => 'value']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sensitiveValueProvider(): array
    {
        return [
            'mot de passe en clair' => ['password=Sup3rSecret!'],
            'jeton bearer' => ['Bearer eyJhbGciOiJIUzI1NiJ9'],
            'jwt' => ['eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijklmnop'],
            'iban' => ['FR7630006000011234567890189'],
            'carte bancaire' => ['4111 1111 1111 1111'],
            'email' => ['jean.dupont@example.test'],
            'clé privée' => ['-----BEGIN PRIVATE KEY-----'],
        ];
    }

    #[DataProvider('sensitiveValueProvider')]
    public function test_sensitive_values_are_rejected_even_on_an_allowed_key(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('donnée sensible');

        AuditMetadata::sanitize(['source' => $value]);
    }

    public function test_property_count_is_limited(): void
    {
        $tooMany = [];

        for ($index = 0; $index < AuditMetadata::MAX_PROPERTIES + 1; $index++) {
            $tooMany['field_'.$index] = $index;
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nombre de métadonnées');

        AuditMetadata::sanitize($tooMany);
    }

    public function test_total_metadata_size_is_limited(): void
    {
        $payload = [];

        for ($index = 0; $index < 9; $index++) {
            $payload['field_'.$index] = str_repeat('a', 255);
        }

        $this->assertGreaterThan(
            AuditMetadata::MAX_TOTAL_SIZE,
            strlen((string) json_encode($payload, JSON_THROW_ON_ERROR)),
        );

        $method = new ReflectionMethod(AuditMetadata::class, 'assertTotalSize');
        $method->setAccessible(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('taille totale');

        $method->invoke(null, $payload);
    }

    public function test_string_value_length_is_limited(): void
    {
        $this->assertSame(
            ['source' => str_repeat('a', 255)],
            AuditMetadata::sanitize(['source' => str_repeat('a', 255)]),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('longueur autorisée');

        AuditMetadata::sanitize(['source' => str_repeat('a', 256)]);
    }

    public function test_invalid_utf8_string_value_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('UTF-8');

        AuditMetadata::sanitize(['source' => "\xB1\x31"]);
    }

    public function test_control_characters_are_rejected(): void
    {
        foreach ([
            "line\nbreak",
            "tab\tvalue",
            "nul\x00byte",
            "delete\x7Fchar",
            "c1\u{0085}control",
            "zero\u{200B}width",
        ] as $value) {
            try {
                AuditMetadata::sanitize(['source' => $value]);

                $this->fail('Une métadonnée contenant un caractère de contrôle doit être refusée.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('caractères de contrôle', $exception->getMessage());
            }
        }
    }

    public function test_non_finite_float_values_are_rejected(): void
    {
        foreach ([NAN, INF, -INF] as $value) {
            try {
                AuditMetadata::sanitize(['source' => $value]);

                $this->fail('Une valeur numérique non finie doit être refusée.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('nombre fini', $exception->getMessage());
            }
        }
    }

    public function test_non_scalar_and_nested_values_are_rejected(): void
    {
        $values = [
            ['nested'],
            ['a' => 1],
            new \stdClass,
            static fn (): int => 1,
            fopen('php://memory', 'r'),
        ];

        foreach ($values as $value) {
            try {
                AuditMetadata::sanitize(['source' => $value]);

                $this->fail('Une valeur non scalaire ou imbriquée doit être refusée.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('scalaire', $exception->getMessage());
            }
        }
    }

    public function test_valid_scalar_metadata_is_accepted(): void
    {
        $properties = [
            'source' => 'api',
            'operation' => 'create',
            'document_type' => 'contract',
        ];

        $this->assertSame($properties, AuditMetadata::sanitize($properties));

        foreach ([null, true, false, 42, 1.5, 'safe'] as $value) {
            $this->assertSame(
                ['source' => $value],
                AuditMetadata::sanitize(['source' => $value]),
            );
        }
    }
}
