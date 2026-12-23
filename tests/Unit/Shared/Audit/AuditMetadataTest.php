<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Support\AuditMetadata;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditMetadataTest extends TestCase
{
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

    public function test_property_count_is_limited(): void
    {
        $allowed = [];

        for ($index = 0; $index < AuditMetadata::MAX_PROPERTIES; $index++) {
            $allowed['field_'.$index] = $index;
        }

        $this->assertCount(AuditMetadata::MAX_PROPERTIES, AuditMetadata::sanitize($allowed));

        $tooMany = $allowed;
        $tooMany['field_extra'] = 1;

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

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('taille totale');

        AuditMetadata::sanitize($payload);
    }

    public function test_invalid_utf8_string_value_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON');

        AuditMetadata::sanitize(['note' => "\xB1\x31"]);
    }

    public function test_non_finite_float_values_are_rejected(): void
    {
        foreach ([NAN, INF, -INF] as $value) {
            try {
                AuditMetadata::sanitize(['ratio' => $value]);

                $this->fail('Une valeur numérique non finie doit être refusée.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('nombre fini', $exception->getMessage());
            }
        }
    }

    public function test_non_scalar_values_are_rejected(): void
    {
        foreach ([['nested'], new \stdClass, static fn (): int => 1, fopen('php://memory', 'r')] as $value) {
            try {
                AuditMetadata::sanitize(['detail' => $value]);

                $this->fail('Une valeur non scalaire doit être refusée.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('scalaire', $exception->getMessage());
            }
        }
    }

    public function test_valid_scalar_metadata_is_accepted(): void
    {
        $properties = [
            'source' => 'api',
            'attempt' => 2,
            'cached' => false,
            'ratio' => 1.5,
            'detail' => null,
        ];

        $this->assertSame($properties, AuditMetadata::sanitize($properties));
    }
}
