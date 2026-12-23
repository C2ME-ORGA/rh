<?php

namespace App\Shared\Audit\Data;

use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Support\AuditAction;
use App\Shared\Audit\Support\AuditMetadata;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

final readonly class AuditEventData
{
    public string $eventUuid;

    public CarbonImmutable $occurredAt;

    /**
     * @var array<string, scalar|null>
     */
    public array $properties;

    /**
     * @param  array<mixed>  $properties
     */
    public function __construct(
        public string $action,
        public AuditActorType $actorType,
        public ?int $actorId = null,
        public ?string $subjectType = null,
        public ?int $subjectId = null,
        public AuditOutcome $outcome = AuditOutcome::Success,
        public ?AuditFailureReason $failureReason = null,
        public ?string $ipAddress = null,
        public ?string $correlationId = null,
        ?string $eventUuid = null,
        ?DateTimeInterface $occurredAt = null,
        array $properties = [],
    ) {
        AuditAction::assertValid($action);

        $this->assertActor($actorType, $actorId);
        $this->assertSubject($subjectType, $subjectId);
        $this->assertOutcome($outcome, $failureReason);
        $this->assertIpAddress($ipAddress);

        if ($correlationId !== null) {
            AuditUuid::assertValid($correlationId, 'correlationId');
        }

        $this->eventUuid = $eventUuid ?? AuditUuid::generate();
        AuditUuid::assertValid($this->eventUuid, 'eventUuid');

        $this->occurredAt = CarbonImmutable::instance($occurredAt ?? new DateTimeImmutable);
        $this->properties = AuditMetadata::sanitize($properties);
    }

    private function assertActor(AuditActorType $actorType, ?int $actorId): void
    {
        if ($actorType === AuditActorType::User) {
            if ($actorId === null || $actorId < 1) {
                throw new InvalidArgumentException(
                    'Un événement Audit avec un acteur utilisateur exige un actorId.',
                );
            }

            return;
        }

        if ($actorId !== null) {
            throw new InvalidArgumentException(
                'Seul un acteur de type utilisateur peut porter un actorId.',
            );
        }
    }

    private function assertSubject(?string $subjectType, ?int $subjectId): void
    {
        if (($subjectType === null) !== ($subjectId === null)) {
            throw new InvalidArgumentException(
                'Les champs subjectType et subjectId doivent être renseignés ensemble ou rester nuls.',
            );
        }

        if ($subjectType !== null && trim($subjectType) === '') {
            throw new InvalidArgumentException('Le champ subjectType ne peut pas être vide.');
        }

        if ($subjectId !== null && $subjectId < 1) {
            throw new InvalidArgumentException('Le champ subjectId doit être un identifiant positif.');
        }
    }

    private function assertOutcome(AuditOutcome $outcome, ?AuditFailureReason $failureReason): void
    {
        if ($outcome === AuditOutcome::Failure && $failureReason === null) {
            throw new InvalidArgumentException(
                'Un événement Audit en échec exige un failureReason.',
            );
        }

        if ($outcome === AuditOutcome::Success && $failureReason !== null) {
            throw new InvalidArgumentException(
                'Un événement Audit réussi ne doit pas porter de failureReason.',
            );
        }
    }

    private function assertIpAddress(?string $ipAddress): void
    {
        if ($ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException("Adresse IP Audit invalide : {$ipAddress}.");
        }
    }
}
