<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Data\AuditEventSummary;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Shared\Audit\Services\AuditEventReader;
use App\Shared\Audit\Support\AuditAction;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

final class AuditFindCommand extends Command
{
    protected $signature = 'audit:find
                            {--id= : Identifiant technique de l’événement}
                            {--event-uuid= : UUID d’événement}
                            {--actor= : Identifiant utilisateur ou type d’acteur (user|system|anonymous)}
                            {--actor-type= : Type d’acteur (user|system|anonymous)}
                            {--actor-id= : Identifiant de l’acteur utilisateur}
                            {--action= : Action Audit exacte}
                            {--resource-type= : Type de ressource}
                            {--resource-id= : Identifiant de ressource}
                            {--subject-type= : Alias de --resource-type}
                            {--subject-id= : Alias de --resource-id}
                            {--outcome= : Résultat (success|failure)}
                            {--result= : Alias de --outcome}
                            {--from= : Début de période (Y-m-d ou date/heure)}
                            {--to= : Fin de période (Y-m-d ou date/heure)}
                            {--correlation-id= : UUID de corrélation}
                            {--limit=25 : Nombre maximal de résultats (1 à 100)}
                            {--page=1 : Page de résultats (à partir de 1)}';

    protected $description = 'Recherche les événements Audit en lecture seule';

    public function handle(AuditEventReader $reader): int
    {
        try {
            $id = $this->positiveIntOption('id', null, PHP_INT_MAX);
            $eventUuid = $this->optionalString('event-uuid');

            if ($eventUuid !== null && ! AuditUuid::isValid($eventUuid)) {
                throw new InvalidArgumentException('UUID d’événement invalide.');
            }

            [$actorType, $actorId] = $this->actorFilters();

            $action = $this->optionalString('action');

            if ($action !== null && ! AuditAction::isValid($action)) {
                throw new InvalidArgumentException('Action Audit invalide.');
            }

            $resourceType = $this->aliasString('resource-type', 'subject-type');
            $resourceId = $this->aliasPositiveInt('resource-id', 'subject-id');

            if ($resourceType !== null) {
                $this->assertResourceType($resourceType);
            }

            $outcome = $this->aliasString('outcome', 'result');

            if ($outcome !== null && AuditOutcome::tryFrom($outcome) === null) {
                throw new InvalidArgumentException('Résultat Audit invalide : success ou failure attendu.');
            }

            $from = $this->parseDateOption('from', false);
            $to = $this->parseDateOption('to', true);

            if ($from !== null && $to !== null && $from->greaterThan($to)) {
                throw new InvalidArgumentException('La date de début doit précéder ou égaler la date de fin.');
            }

            $correlationId = $this->optionalString('correlation-id');

            if ($correlationId !== null && ! AuditUuid::isValid($correlationId)) {
                throw new InvalidArgumentException('UUID de corrélation invalide.');
            }

            $limit = $this->positiveIntOption('limit', 25, 100);
            $page = $this->positiveIntOption('page', 1, 1_000_000);

            if ($limit === null || $page === null) {
                throw new InvalidArgumentException('Pagination invalide.');
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return 2;
        }

        try {
            $result = $reader->search(
                id: $id,
                eventUuid: $eventUuid,
                actorType: $actorType,
                actorId: $actorId,
                action: $action,
                subjectType: $resourceType,
                subjectId: $resourceId,
                outcome: $outcome,
                from: $from,
                to: $to,
                correlationId: $correlationId,
                limit: $limit,
                offset: ($page - 1) * $limit,
            );
        } catch (Throwable $exception) {
            $this->error('Recherche Audit impossible ('.class_basename($exception).').');

            return 2;
        }

        $rows = [];

        foreach ($result['items'] as $item) {
            $rows[] = [
                $item->id,
                $item->occurredAt?->format('Y-m-d H:i:s') ?? '—',
                $item->action,
                $this->actorLabel($item),
                $this->resourceLabel($item),
                $this->outcomeLabel($item),
                $item->eventUuid,
                $item->correlationId !== '' ? $item->correlationId : '—',
            ];
        }

        if ($rows === []) {
            $this->info('Aucun événement Audit trouvé.');
        } else {
            $this->table(
                ['ID', 'Date', 'Action', 'Acteur', 'Ressource', 'Résultat', 'Event UUID', 'Corrélation'],
                $rows,
            );
        }

        $this->line(sprintf(
            'Total : %d événement(s) — page %d, limite %d, affichés : %d.',
            $result['total'],
            $page,
            $limit,
            count($rows),
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private function actorFilters(): array
    {
        $actorType = $this->optionalString('actor-type');
        $actorId = $this->positiveIntOption('actor-id', null, PHP_INT_MAX);
        $actor = $this->optionalString('actor');

        if ($actor !== null) {
            if (AuditActorType::tryFrom($actor) !== null) {
                if ($actorType !== null && $actorType !== $actor) {
                    throw new InvalidArgumentException('Options --actor et --actor-type contradictoires.');
                }

                $actorType = $actor;
            } else {
                $parsedActorId = filter_var($actor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                if ($parsedActorId === false) {
                    throw new InvalidArgumentException('Acteur invalide : identifiant positif ou type user, system, anonymous attendu.');
                }

                if ($actorId !== null && $actorId !== $parsedActorId) {
                    throw new InvalidArgumentException('Options --actor et --actor-id contradictoires.');
                }

                $actorId = $parsedActorId;

                if ($actorType === null) {
                    $actorType = AuditActorType::User->value;
                }
            }
        }

        if ($actorType !== null) {
            $type = AuditActorType::tryFrom($actorType);

            if ($type === null) {
                throw new InvalidArgumentException('Type d’acteur invalide : user, system ou anonymous attendu.');
            }

            if ($type !== AuditActorType::User && $actorId !== null) {
                throw new InvalidArgumentException('Un identifiant d’acteur n’est autorisé que pour le type user.');
            }
        } elseif ($actorId !== null) {
            $actorType = AuditActorType::User->value;
        }

        return [$actorType, $actorId];
    }

    private function aliasString(string $primary, string $alias): ?string
    {
        $first = $this->optionalString($primary);
        $second = $this->optionalString($alias);

        if ($first !== null && $second !== null && $first !== $second) {
            throw new InvalidArgumentException("Options --{$primary} et --{$alias} contradictoires.");
        }

        return $first ?? $second;
    }

    private function aliasPositiveInt(string $primary, string $alias): ?int
    {
        $first = $this->positiveIntOption($primary, null, PHP_INT_MAX);
        $second = $this->positiveIntOption($alias, null, PHP_INT_MAX);

        if ($first !== null && $second !== null && $first !== $second) {
            throw new InvalidArgumentException("Options --{$primary} et --{$alias} contradictoires.");
        }

        return $first ?? $second;
    }

    private function optionalString(string $name): ?string
    {
        $value = $this->option($name);

        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Option --{$name} invalide.");
        }

        $value = trim($value);

        if ($value === '') {
            throw new InvalidArgumentException("Option --{$name} vide.");
        }

        return $value;
    }

    private function positiveIntOption(string $name, ?int $default, int $max): ?int
    {
        $value = $this->option($name);

        if ($value === null) {
            return $default;
        }

        if (is_int($value)) {
            $parsed = $value >= 1 && $value <= $max ? $value : false;
        } else {
            $parsed = filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => $max],
            ]);
        }

        if ($parsed === false) {
            throw new InvalidArgumentException("Option --{$name} invalide : entier positif attendu.");
        }

        return $parsed;
    }

    private function assertResourceType(string $type): void
    {
        if (
            strlen($type) > 255
            || preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\\.\-]*$/', $type) !== 1
        ) {
            throw new InvalidArgumentException('Type de ressource invalide.');
        }
    }

    private function parseDateOption(string $name, bool $endOfDay): ?CarbonImmutable
    {
        $value = $this->optionalString($name);

        if ($value === null) {
            return null;
        }

        $timezone = (string) config('app.timezone', 'UTC');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);

            if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException("Date invalide pour --{$name}.");
            }

            return $endOfDay ? $date->endOfDay() : $date->startOfDay();
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            throw new InvalidArgumentException("Date invalide pour --{$name}.");
        }

        try {
            return CarbonImmutable::parse($value, $timezone);
        } catch (Throwable) {
            throw new InvalidArgumentException("Date invalide pour --{$name}.");
        }
    }

    private function actorLabel(AuditEventSummary $item): string
    {
        if ($item->actorType === null) {
            return $item->actorId === null ? 'Inconnu' : 'Inconnu #'.$item->actorId;
        }

        return $item->actorId === null
            ? $item->actorType
            : $item->actorType.' #'.$item->actorId;
    }

    private function resourceLabel(AuditEventSummary $item): string
    {
        if ($item->subjectType === null && $item->subjectId === null) {
            return '—';
        }

        if ($item->subjectType === null) {
            return '#'.$item->subjectId;
        }

        return $item->subjectId === null
            ? $item->subjectType
            : $item->subjectType.' #'.$item->subjectId;
    }

    private function outcomeLabel(AuditEventSummary $item): string
    {
        if ($item->outcome === null) {
            return '—';
        }

        return $item->failureReason === null
            ? $item->outcome
            : $item->outcome.' ('.$item->failureReason.')';
    }
}
