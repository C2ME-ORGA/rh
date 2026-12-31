<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Notifications\Services\NotificationReconciliationService;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use App\Shared\Notifications\Support\NotificationReconciliationException;
use App\Shared\Notifications\Support\NotificationReconciliationResolution;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

final class ResolveNotificationUncertainCommand extends Command
{
    protected $signature = 'notifications:resolve-uncertain
                            {distribution : Identifiant UUID de la distribution à réconcilier}
                            {--actor= : Adresse e-mail de l’administrateur technique acteur}
                            {--decision= : confirmed_succeeded, confirmed_not_sent_retry, confirmed_not_sent_terminal ou keep_uncertain}
                            {--justification= : Justification obligatoire de la résolution}
                            {--evidence-reference= : Référence de preuve externe}
                            {--worker-quiescence-reference= : Référence de preuve de quiescence du worker}
                            {--worker-quiescence-confirmed-at= : Date ISO 8601 de confirmation de quiescence}
                            {--force : Exécute sans demande de confirmation interactive}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Enregistre une résolution explicite et prouvée d’une distribution uncertain';

    public function handle(
        NotificationReconciliationService $reconciliation,
        AuthorizationService $authorization,
    ): int {
        $json = (bool) $this->option('json');

        if (PHP_SAPI !== 'cli') {
            return $this->errorOutput(
                $json,
                'Cette commande est réservée à l’interface en ligne de commande.',
            );
        }

        $distributionId = trim((string) $this->argument('distribution'));

        if (! Str::isUuid($distributionId)) {
            return $this->errorOutput($json, 'Identifiant de distribution invalide.', self::INVALID);
        }

        $actorEmail = trim((string) $this->option('actor'));

        if ($actorEmail === '' || filter_var($actorEmail, FILTER_VALIDATE_EMAIL) === false) {
            return $this->errorOutput($json, 'Acteur technique obligatoire.', self::INVALID);
        }

        $decisionValue = $this->stringOption('decision');

        if ($decisionValue === null) {
            return $this->errorOutput($json, 'Décision de résolution obligatoire.', self::INVALID);
        }

        $decision = NotificationReconciliationDecision::tryFrom($decisionValue);

        if (
            ! $decision instanceof NotificationReconciliationDecision
            || $decision === NotificationReconciliationDecision::Unresolved
        ) {
            return $this->errorOutput($json, 'Décision de résolution invalide.', self::INVALID);
        }

        $justification = $this->stringOption('justification');

        if ($justification === null) {
            return $this->errorOutput($json, 'Justification obligatoire.', self::INVALID);
        }

        $evidenceReference = $this->stringOption('evidence-reference');
        $workerQuiescenceReference = $this->stringOption('worker-quiescence-reference');
        $workerQuiescenceConfirmedAt = null;
        $dateOption = $this->option('worker-quiescence-confirmed-at');

        if ($dateOption !== null) {
            $rawDate = trim($dateOption);

            if ($rawDate === '') {
                return $this->errorOutput(
                    $json,
                    'Option --worker-quiescence-confirmed-at invalide.',
                    self::INVALID,
                );
            }

            $workerQuiescenceConfirmedAt = $this->parseQuiescenceDate($rawDate);

            if (! $workerQuiescenceConfirmedAt instanceof CarbonImmutable) {
                return $this->errorOutput(
                    $json,
                    'Option --worker-quiescence-confirmed-at invalide.',
                    self::INVALID,
                );
            }
        }

        try {
            $actor = $this->findAuthorizedActor($actorEmail, $authorization);
        } catch (Throwable) {
            return $this->errorOutput($json, 'La vérification de l’acteur a échoué.');
        }

        if (! $actor instanceof User) {
            return $this->errorOutput(
                $json,
                'Acteur non autorisé à effectuer une résolution de notification.',
            );
        }

        if (! (bool) $this->option('force')) {
            if (! $this->input->isInteractive()) {
                return $this->errorOutput(
                    $json,
                    'Confirmation requise. Utilisez --force pour une exécution non interactive.',
                );
            }

            if (! $this->confirm(
                sprintf(
                    'Confirmer la résolution %s pour la distribution %s ?',
                    $decision->value,
                    $distributionId,
                ),
                false,
            )) {
                if ($json) {
                    return $this->errorOutput(true, 'Résolution annulée.');
                }

                $this->warn('Résolution annulée.');

                return self::FAILURE;
            }
        }

        try {
            $actor = $this->findAuthorizedActor($actorEmail, $authorization);
        } catch (Throwable) {
            return $this->errorOutput($json, 'La vérification de l’acteur a échoué.');
        }

        if (! $actor instanceof User) {
            return $this->errorOutput(
                $json,
                'Acteur non autorisé à effectuer une résolution de notification.',
            );
        }

        try {
            $reconciliation->resolveUncertain(
                $distributionId,
                new NotificationReconciliationResolution(
                    decision: $decision,
                    actorType: 'user',
                    actorId: (string) $actor->getKey(),
                    justification: $justification,
                    evidenceReference: $evidenceReference,
                    workerQuiescenceReference: $workerQuiescenceReference,
                    workerQuiescenceConfirmedAt: $workerQuiescenceConfirmedAt,
                ),
            );
        } catch (NotificationReconciliationException $exception) {
            return $this->errorOutput($json, $exception->getMessage());
        } catch (Throwable) {
            return $this->errorOutput($json, 'La réconciliation des notifications est indisponible.');
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                'distribution_id' => $distributionId,
                'decision' => $decision->value,
            ]) ? self::SUCCESS : self::INVALID;
        }

        $this->info(sprintf(
            'Résolution de la distribution %s enregistrée (%s).',
            $distributionId,
            $decision->value,
        ));

        return self::SUCCESS;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function findAuthorizedActor(string $actorEmail, AuthorizationService $authorization): ?User
    {
        $actor = User::query()->where('email', $actorEmail)->first();

        if (! $actor instanceof User) {
            return null;
        }

        return $authorization->hasRole($actor, SystemRole::TechnicalAdmin->value)
            ? $actor
            : null;
    }

    private function parseQuiescenceDate(string $rawDate): ?CarbonImmutable
    {
        $parsed = $this->parseStrictIsoDate($rawDate);

        if (! $parsed instanceof DateTimeImmutable) {
            return null;
        }

        if ($parsed->getTimestamp() > now()->getTimestamp()) {
            return null;
        }

        try {
            $timezone = new DateTimeZone((string) config('app.timezone', 'Europe/Paris'));
        } catch (Throwable) {
            return null;
        }

        return CarbonImmutable::instance($parsed)->setTimezone($timezone);
    }

    private function parseStrictIsoDate(string $value): ?DateTimeImmutable
    {
        $parsed = $this->parseStrictDate($value, DATE_ATOM);

        if ($parsed instanceof DateTimeImmutable) {
            return $parsed;
        }

        $parsedUtc = $this->parseStrictDate($value, 'Y-m-d\TH:i:s\Z');

        if (! $parsedUtc instanceof DateTimeImmutable) {
            return null;
        }

        try {
            return $parsedUtc->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function parseStrictDate(string $value, string $format): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat($format, $value);

        if (! $parsed instanceof DateTimeImmutable) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();

        if (
            is_array($errors)
            && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
        ) {
            return null;
        }

        return $parsed->format($format) === $value ? $parsed : null;
    }

    private function errorOutput(bool $json, string $message, int $exitCode = self::FAILURE): int
    {
        if ($json) {
            $this->writeJson([
                'status' => 'error',
                'error' => $message,
            ]);
        } else {
            $this->error($message);
        }

        return $exitCode;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeJson(array $payload): bool
    {
        try {
            $encoded = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException) {
            $this->output->writeln('{"status":"error","error":"Sérialisation JSON impossible."}');

            return false;
        }

        $this->output->writeln($encoded);

        return true;
    }
}
