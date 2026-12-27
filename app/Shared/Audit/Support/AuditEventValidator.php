<?php

namespace App\Shared\Audit\Support;

use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Règles d'intégrité centralisées du domaine Audit.
 *
 * Le DTO AuditEventData applique ces règles dès sa construction et le logger
 * les rejoue avant toute persistance afin qu'aucun événement incohérent ne
 * puisse être écrit, même via un chemin interne.
 */
final class AuditEventValidator
{
    public static function assertValid(AuditEventData $event): void
    {
        AuditAction::assertValid($event->action);

        self::assertActor($event->actorType, $event->actorId);
        self::assertSubject($event->subjectType, $event->subjectId);
        self::assertOutcome($event->outcome, $event->failureReason);
        self::assertIpAddress($event->ipAddress);
        self::assertOccurredAt($event->occurredAt);

        AuditUuid::assertValid($event->eventUuid, 'eventUuid');

        if ($event->correlationId !== null) {
            AuditUuid::assertValid($event->correlationId, 'correlationId');
        }

        AuditMetadata::sanitize($event->properties);
    }

    public static function assertSuccessEvent(AuditEventData $event): void
    {
        self::assertValid($event);

        if ($event->outcome !== AuditOutcome::Success || $event->failureReason !== null) {
            throw new InvalidArgumentException(
                'Un événement Audit enregistré après une opération réussie doit avoir un résultat success sans motif d’échec.',
            );
        }
    }

    public static function assertFailureEvent(AuditEventData $event): void
    {
        self::assertValid($event);

        if ($event->outcome !== AuditOutcome::Failure || $event->failureReason === null) {
            throw new InvalidArgumentException(
                'Un événement Audit d’échec doit avoir un résultat failure et un motif normalisé.',
            );
        }
    }

    public static function assertActor(AuditActorType $actorType, ?int $actorId): void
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

    public static function assertSubject(?string $subjectType, ?int $subjectId): void
    {
        if (($subjectType === null) !== ($subjectId === null)) {
            throw new InvalidArgumentException(
                'Les champs subjectType et subjectId doivent être renseignés ensemble ou rester nuls.',
            );
        }

        if ($subjectId !== null && $subjectId < 1) {
            throw new InvalidArgumentException('Le champ subjectId doit être un identifiant positif.');
        }

        if ($subjectType === null) {
            return;
        }

        if (
            $subjectType === ''
            || strlen($subjectType) > 255
            || preg_match('/[\x00-\x1F\x7F]/', $subjectType) === 1
            || preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\\.\-]*$/', $subjectType) !== 1
        ) {
            throw new InvalidArgumentException(
                'Le champ subjectType doit être un identifiant de ressource valide.',
            );
        }
    }

    public static function assertOutcome(AuditOutcome $outcome, ?AuditFailureReason $failureReason): void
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

    public static function assertIpAddress(?string $ipAddress): void
    {
        if ($ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException("Adresse IP Audit invalide : {$ipAddress}.");
        }
    }

    public static function assertOccurredAt(CarbonImmutable $occurredAt): void
    {
        if ($occurredAt->greaterThan(CarbonImmutable::now())) {
            throw new InvalidArgumentException(
                'La date d’un événement Audit ne peut pas être dans le futur.',
            );
        }
    }
}
