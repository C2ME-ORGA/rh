<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditEventDataTest extends TestCase
{
    public function test_event_uuid_is_generated_when_omitted(): void
    {
        $first = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        );
        $second = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        );

        $this->assertTrue(AuditUuid::isValid($first->eventUuid));
        $this->assertTrue(AuditUuid::isValid($second->eventUuid));
        $this->assertNotSame($first->eventUuid, $second->eventUuid);
    }

    public function test_provided_event_uuid_and_correlation_id_are_kept(): void
    {
        $eventUuid = (string) Str::uuid();
        $correlationId = (string) Str::uuid();

        $event = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            correlationId: $correlationId,
            eventUuid: $eventUuid,
        );

        $this->assertSame($eventUuid, $event->eventUuid);
        $this->assertSame($correlationId, $event->correlationId);
    }

    public function test_optional_fields_default_to_null(): void
    {
        $event = new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::Anonymous,
        );

        $this->assertNull($event->actorId);
        $this->assertNull($event->subjectType);
        $this->assertNull($event->subjectId);
        $this->assertNull($event->failureReason);
        $this->assertNull($event->ipAddress);
        $this->assertNull($event->correlationId);
        $this->assertSame([], $event->properties);
        $this->assertSame(AuditOutcome::Success, $event->outcome);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidEventProvider(): array
    {
        return [
            'action sans domaine' => [['action' => 'created', 'actorType' => AuditActorType::System]],
            'action majuscule' => [['action' => 'User.created', 'actorType' => AuditActorType::System]],
            'action vide' => [['action' => '', 'actorType' => AuditActorType::System]],
            'action trop longue' => [['action' => 'user.'.str_repeat('a', 150), 'actorType' => AuditActorType::System]],
            'acteur utilisateur sans identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::User],
            ],
            'acteur utilisateur avec identifiant nul' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::User, 'actorId' => 0],
            ],
            'acteur système avec identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'actorId' => 5],
            ],
            'acteur anonyme avec identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::Anonymous, 'actorId' => 5],
            ],
            'sujet sans identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'subjectType' => 'employee'],
            ],
            'identifiant sans sujet' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'subjectId' => 12],
            ],
            'sujet vide' => [
                [
                    'action' => 'user.created',
                    'actorType' => AuditActorType::System,
                    'subjectType' => '',
                    'subjectId' => 12,
                ],
            ],
            'sujet invalide' => [
                [
                    'action' => 'user.created',
                    'actorType' => AuditActorType::System,
                    'subjectType' => 'employee type',
                    'subjectId' => 12,
                ],
            ],
            'sujet contrôle' => [
                [
                    'action' => 'user.created',
                    'actorType' => AuditActorType::System,
                    'subjectType' => "employee\n",
                    'subjectId' => 12,
                ],
            ],
            'identifiant sujet nul ou négatif' => [
                [
                    'action' => 'user.created',
                    'actorType' => AuditActorType::System,
                    'subjectType' => 'employee',
                    'subjectId' => 0,
                ],
            ],
            'échec sans motif' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'outcome' => AuditOutcome::Failure],
            ],
            'succès avec motif' => [
                [
                    'action' => 'user.created',
                    'actorType' => AuditActorType::System,
                    'outcome' => AuditOutcome::Success,
                    'failureReason' => AuditFailureReason::TechnicalError,
                ],
            ],
            'ip invalide' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'ipAddress' => 'not-an-ip'],
            ],
            'correlation non uuid' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'correlationId' => 'abc'],
            ],
            'event uuid non uuid' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'eventUuid' => 'abc'],
            ],
            'date future' => [
                [
                    'action' => 'user.created',
                    'actorType' => AuditActorType::System,
                    'occurredAt' => CarbonImmutable::now()->addMinute(),
                ],
            ],
            'métadonnée imbriquée' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => ['source' => ['a' => 1]]],
            ],
            'métadonnée objet' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => ['source' => new \stdClass]],
            ],
            'métadonnée clé numérique' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => [0 => 'value']],
            ],
            'métadonnée clé inconnue' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => ['custom_key' => 'value']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('invalidEventProvider')]
    public function test_invalid_event_data_is_rejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AuditEventData(...$arguments);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function forbiddenPropertyKeyProvider(): array
    {
        return [
            'mot de passe' => ['password'],
            'token' => ['access_token'],
            'secret' => ['client_secret'],
            'ancienne valeur' => ['old_email'],
            'nouvelle valeur' => ['new_email'],
            'diff' => ['changes'],
            'attributs eloquents' => ['attributes'],
            'contenu document' => ['document_content'],
            'clé réservée' => ['outcome'],
            'clé invalide' => ['Invalid Key'],
            'clé hors liste blanche' => ['custom'],
        ];
    }

    #[DataProvider('forbiddenPropertyKeyProvider')]
    public function test_forbidden_or_invalid_metadata_keys_are_rejected(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            properties: [$key => 'value'],
        );
    }

    public function test_metadata_string_length_and_control_characters_are_restricted(): void
    {
        foreach ([str_repeat('a', 256), "line\nbreak", "nul\x00byte"] as $value) {
            try {
                new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                    properties: ['source' => $value],
                );

                $this->fail('Une métadonnée non sûre doit être refusée.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_safe_scalar_metadata_is_accepted(): void
    {
        $event = new AuditEventData(
            action: 'sensitive_data.accessed',
            actorType: AuditActorType::User,
            actorId: 7,
            subjectType: 'employee',
            subjectId: 12,
            ipAddress: '192.0.2.10',
            properties: [
                'source' => 'api',
                'operation' => 'read',
                'document_type' => 'contract',
            ],
        );

        $this->assertSame([
            'source' => 'api',
            'operation' => 'read',
            'document_type' => 'contract',
        ], $event->properties);
    }

    public function test_scalar_types_are_accepted_for_whitelisted_keys(): void
    {
        foreach ([null, true, false, 42, 1.5, 'safe'] as $value) {
            $event = new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
                properties: ['source' => $value],
            );

            $this->assertSame(['source' => $value], $event->properties);
        }
    }
}
