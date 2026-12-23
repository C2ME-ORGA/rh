<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Support\AuditUuid;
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
            'acteur utilisateur sans identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::User],
            ],
            'acteur système avec identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'actorId' => 5],
            ],
            'sujet sans identifiant' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'subjectType' => 'employee'],
            ],
            'identifiant sans sujet' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'subjectId' => 12],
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
            'métadonnée imbriquée' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => ['context' => ['a' => 1]]],
            ],
            'métadonnée objet' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => ['context' => new \stdClass]],
            ],
            'métadonnée clé numérique' => [
                ['action' => 'user.created', 'actorType' => AuditActorType::System, 'properties' => [0 => 'value']],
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
                    properties: ['note' => $value],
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
                'attempt' => 2,
                'cached' => false,
                'ratio' => 1.5,
                'detail' => null,
            ],
        );

        $this->assertSame([
            'source' => 'api',
            'attempt' => 2,
            'cached' => false,
            'ratio' => 1.5,
            'detail' => null,
        ], $event->properties);
    }
}
