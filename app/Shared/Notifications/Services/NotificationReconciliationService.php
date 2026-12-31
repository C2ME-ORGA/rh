<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationReconciliation;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use App\Shared\Notifications\Support\NotificationReconciliationResolution;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Détecte, réconcilie et résout explicitement les issues incertaines.
 */
final class NotificationReconciliationService
{
    public function __construct(
        private readonly NotificationRetryPolicy $retryPolicy,
        private readonly NotificationDistributionScheduler $scheduler,
    ) {}

    public function reconcileStaleProcessing(?int $limit = null): int
    {
        $limit ??= max(1, (int) config('notifications.reconciliation.batch_size', 100));
        $cutoff = now()->subSeconds($this->staleAfterSeconds());

        try {
            $ids = NotificationDistribution::query()
                ->where('status', NotificationDistributionStatus::Processing->value)
                ->whereHas('attempts', function (Builder $query) use ($cutoff): void {
                    $query->where('status', NotificationAttemptStatus::Processing->value)
                        ->whereRaw(
                            'COALESCE(notification_attempts.execution_started_at, notification_attempts.started_at) <= ?',
                            [$cutoff],
                        );
                })
                ->orderBy('last_attempt_at')
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id');
        } catch (Throwable) {
            throw new RuntimeException('La réconciliation des notifications est indisponible.');
        }

        $count = 0;

        foreach ($ids as $id) {
            if ($this->reconcileStaleDistribution((string) $id, $cutoff)) {
                $count++;
            }
        }

        return $count;
    }

    public function resolveUncertain(
        string $distributionId,
        NotificationReconciliationResolution $resolution,
    ): void {
        $this->assertResolutionIsComplete($resolution);

        if ($resolution->decision === NotificationReconciliationDecision::Unresolved) {
            throw new InvalidArgumentException('Une décision de résolution explicite est requise.');
        }

        try {
            $nextAttemptAt = DB::transaction(function () use ($distributionId, $resolution): ?DateTimeInterface {
                $now = now();

                $distribution = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $distribution instanceof NotificationDistribution
                    || $distribution->status !== NotificationDistributionStatus::Uncertain
                    || $distribution->claim_token !== null
                ) {
                    throw new RuntimeException('La distribution n’est pas en attente de réconciliation.');
                }

                $attempt = NotificationAttempt::query()
                    ->where('distribution_id', $distribution->id)
                    ->orderByDesc('attempt_number')
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $attempt instanceof NotificationAttempt
                    || $attempt->status !== NotificationAttemptStatus::Completed
                    || $attempt->result !== NotificationAttemptResult::Uncertain
                ) {
                    throw new RuntimeException('La tentative associée n’est pas réconciliable.');
                }

                $targetStatus = NotificationDistributionStatus::Uncertain;
                $nextAttemptAt = null;
                $processedAt = null;

                if ($resolution->decision === NotificationReconciliationDecision::ConfirmedSucceeded) {
                    $targetStatus = NotificationDistributionStatus::Succeeded;
                    $processedAt = $now;
                } elseif ($resolution->decision === NotificationReconciliationDecision::ConfirmedNotSentTerminal) {
                    $targetStatus = NotificationDistributionStatus::DefinitiveFailed;
                    $processedAt = $now;
                } elseif ($resolution->decision === NotificationReconciliationDecision::ConfirmedNotSentRetry) {
                    $nextAttemptAt = $this->retryPolicy->nextAttemptAt(
                        $distribution->id,
                        $attempt->attempt_number,
                        $distribution->created_at ?? $now,
                        $now,
                    );

                    if ($nextAttemptAt === null) {
                        throw new RuntimeException('La politique de reprise ne permet pas de nouvelle tentative.');
                    }

                    $targetStatus = NotificationDistributionStatus::RetryPending;
                }

                $updated = NotificationDistribution::query()
                    ->whereKey($distribution->id)
                    ->where('status', NotificationDistributionStatus::Uncertain->value)
                    ->whereNull('claim_token')
                    ->update([
                        'status' => $targetStatus->value,
                        'claim_token' => null,
                        'next_attempt_at' => $nextAttemptAt,
                        'processed_at' => $processedAt,
                        'updated_at' => $now,
                    ]);

                if ($updated !== 1) {
                    throw new RuntimeException('La distribution a changé pendant la réconciliation.');
                }

                $reconciliation = NotificationReconciliation::query()
                    ->where('attempt_id', $attempt->id)
                    ->lockForUpdate()
                    ->first();

                if (! $reconciliation instanceof NotificationReconciliation) {
                    $reconciliation = new NotificationReconciliation;
                    $reconciliation->id = (string) Str::uuid();
                    $reconciliation->distribution_id = $distribution->id;
                    $reconciliation->attempt_id = $attempt->id;
                    $reconciliation->detected_at = $now;
                    $reconciliation->detected_reason = 'manual_resolution';
                }

                $reconciliation->before_status = NotificationDistributionStatus::Uncertain->value;
                $reconciliation->after_status = $targetStatus->value;
                $reconciliation->decision = $resolution->decision;
                $reconciliation->justification = trim($resolution->justification);
                $reconciliation->evidence_reference = $this->nullableTrimmed($resolution->evidenceReference);
                $reconciliation->actor_type = trim($resolution->actorType);
                $reconciliation->actor_id = trim($resolution->actorId);
                $reconciliation->worker_quiescence_reference = $this->nullableTrimmed($resolution->workerQuiescenceReference);
                $reconciliation->worker_quiescence_confirmed_at = $resolution->workerQuiescenceConfirmedAt === null
                    ? null
                    : Carbon::instance($resolution->workerQuiescenceConfirmedAt);
                $reconciliation->resolved_at = $now;
                $reconciliation->save();

                return $nextAttemptAt;
            });
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('La réconciliation des notifications est indisponible.');
        }

        if ($nextAttemptAt instanceof DateTimeInterface) {
            try {
                $this->scheduler->scheduleRetry($distributionId, $nextAttemptAt);
            } catch (Throwable) {
                throw new RuntimeException('La programmation de la notification a échoué.');
            }
        }
    }

    private function reconcileStaleDistribution(string $distributionId, DateTimeInterface $cutoff): bool
    {
        try {
            $result = DB::transaction(function () use ($distributionId, $cutoff): array|false {
                $now = now();
                $distribution = NotificationDistribution::query()
                    ->whereKey($distributionId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $distribution instanceof NotificationDistribution
                    || $distribution->status !== NotificationDistributionStatus::Processing
                ) {
                    return false;
                }

                $attempt = NotificationAttempt::query()
                    ->where('distribution_id', $distribution->id)
                    ->where('status', NotificationAttemptStatus::Processing->value)
                    ->orderByDesc('attempt_number')
                    ->lockForUpdate()
                    ->first();

                if (! $attempt instanceof NotificationAttempt) {
                    return false;
                }

                $referenceTime = $attempt->execution_started_at ?? $attempt->started_at;

                if ($referenceTime->getTimestamp() > $cutoff->getTimestamp()) {
                    return false;
                }

                if (
                    $distribution->claim_token !== null
                    && (
                        ! is_string($attempt->claim_token)
                        || ! hash_equals($distribution->claim_token, $attempt->claim_token)
                    )
                ) {
                    return false;
                }

                if ($attempt->execution_started_at === null) {
                    return $this->reconcileBeforeExecution($distribution, $attempt, $now);
                }

                if ($distribution->channel === NotificationChannel::Internal) {
                    return $this->reconcileInternalAfterExecution($distribution, $attempt, $now);
                }

                return $this->reconcileEmailAfterExecution($distribution, $attempt, $now);
            });
        } catch (Throwable) {
            throw new RuntimeException('La réconciliation des notifications est indisponible.');
        }

        if ($result === false) {
            return false;
        }

        if ($result['nextAttemptAt'] instanceof DateTimeInterface) {
            try {
                $this->scheduler->scheduleRetry($distributionId, $result['nextAttemptAt']);
            } catch (Throwable) {
                throw new RuntimeException('La programmation de la notification a échoué.');
            }
        }

        return true;
    }

    /**
     * @return array{nextAttemptAt: DateTimeInterface|null}
     */
    private function reconcileBeforeExecution(
        NotificationDistribution $distribution,
        NotificationAttempt $attempt,
        DateTimeInterface $now,
    ): array {
        $this->updateAttemptAsFailed(
            $attempt,
            NotificationFailureCategory::Internal,
            'worker_interrupted_before_execution',
            'Le traitement de la notification s’est interrompu avant l’exécution du canal.',
            $now,
        );

        $nextAttemptAt = $this->retryPolicy->nextAttemptAt(
            $distribution->id,
            $attempt->attempt_number,
            $distribution->created_at ?? $now,
            $now,
        );

        $this->updateDistributionAfterReconciliation(
            $distribution,
            $attempt,
            $nextAttemptAt !== null
                ? NotificationDistributionStatus::RetryPending
                : NotificationDistributionStatus::DefinitiveFailed,
            $nextAttemptAt,
            $nextAttemptAt !== null ? null : $now,
            $now,
        );

        $this->recordReconciliation(
            $distribution,
            $attempt,
            'worker_interrupted_before_execution',
            NotificationDistributionStatus::Processing->value,
            $nextAttemptAt !== null
                ? NotificationDistributionStatus::RetryPending->value
                : NotificationDistributionStatus::DefinitiveFailed->value,
            $nextAttemptAt !== null
                ? NotificationReconciliationDecision::ConfirmedNotSentRetry
                : NotificationReconciliationDecision::ConfirmedNotSentTerminal,
            'Interruption prouvée avant le marqueur d’exécution.',
            $attempt->id,
            $now,
        );

        return ['nextAttemptAt' => $nextAttemptAt];
    }

    /**
     * @return array{nextAttemptAt: DateTimeInterface|null}
     */
    private function reconcileInternalAfterExecution(
        NotificationDistribution $distribution,
        NotificationAttempt $attempt,
        DateTimeInterface $now,
    ): array {
        $exists = DB::table('notifications')->where('id', $attempt->id)->exists();

        if ($exists) {
            $this->updateAttemptAsSucceeded($attempt, $attempt->id, $now);
            $this->updateDistributionAfterReconciliation(
                $distribution,
                $attempt,
                NotificationDistributionStatus::Succeeded,
                null,
                $now,
                $now,
            );
            $this->recordReconciliation(
                $distribution,
                $attempt,
                'worker_interrupted_after_execution',
                NotificationDistributionStatus::Processing->value,
                NotificationDistributionStatus::Succeeded->value,
                NotificationReconciliationDecision::ConfirmedSucceeded,
                'Notification interne durable retrouvée par son identifiant de tentative.',
                $attempt->id,
                $now,
            );

            return ['nextAttemptAt' => null];
        }

        $this->updateAttemptAsFailed(
            $attempt,
            NotificationFailureCategory::Internal,
            'internal_delivery_not_persisted',
            'La notification interne n’a pas été enregistrée durablement.',
            $now,
        );

        $nextAttemptAt = $this->retryPolicy->nextAttemptAt(
            $distribution->id,
            $attempt->attempt_number,
            $distribution->created_at ?? $now,
            $now,
        );

        $this->updateDistributionAfterReconciliation(
            $distribution,
            $attempt,
            $nextAttemptAt !== null
                ? NotificationDistributionStatus::RetryPending
                : NotificationDistributionStatus::DefinitiveFailed,
            $nextAttemptAt,
            $nextAttemptAt !== null ? null : $now,
            $now,
        );

        $this->recordReconciliation(
            $distribution,
            $attempt,
            'worker_interrupted_after_execution',
            NotificationDistributionStatus::Processing->value,
            $nextAttemptAt !== null
                ? NotificationDistributionStatus::RetryPending->value
                : NotificationDistributionStatus::DefinitiveFailed->value,
            $nextAttemptAt !== null
                ? NotificationReconciliationDecision::ConfirmedNotSentRetry
                : NotificationReconciliationDecision::ConfirmedNotSentTerminal,
            'Absence de la notification interne confirmée sous verrou de distribution.',
            $attempt->id,
            $now,
        );

        return ['nextAttemptAt' => $nextAttemptAt];
    }

    /**
     * @return array{nextAttemptAt: DateTimeInterface|null}
     */
    private function reconcileEmailAfterExecution(
        NotificationDistribution $distribution,
        NotificationAttempt $attempt,
        DateTimeInterface $now,
    ): array {
        $updated = NotificationAttempt::query()
            ->whereKey($attempt->id)
            ->where('claim_token', $attempt->claim_token)
            ->where('status', NotificationAttemptStatus::Processing->value)
            ->whereNull('result')
            ->update([
                'status' => NotificationAttemptStatus::Completed->value,
                'result' => NotificationAttemptResult::Uncertain->value,
                'completed_at' => $now,
                'failure_category' => NotificationFailureCategory::Uncertain->value,
                'result_code' => 'worker_interrupted_after_execution_started',
                'result_message' => 'L’issue de l’envoi de la notification est indéterminée.',
                'updated_at' => $now,
            ]);

        if ($updated !== 1) {
            throw new RuntimeException('Transition de tentative impossible.');
        }

        $this->updateDistributionAfterReconciliation(
            $distribution,
            $attempt,
            NotificationDistributionStatus::Uncertain,
            null,
            null,
            $now,
        );

        $this->recordReconciliation(
            $distribution,
            $attempt,
            'worker_interrupted_after_execution',
            NotificationDistributionStatus::Processing->value,
            NotificationDistributionStatus::Uncertain->value,
            NotificationReconciliationDecision::Unresolved,
            'Exécution commencée sans preuve d’acceptation ou de non-acceptation.',
            null,
            null,
        );

        return ['nextAttemptAt' => null];
    }

    private function updateAttemptAsFailed(
        NotificationAttempt $attempt,
        NotificationFailureCategory $category,
        string $code,
        string $message,
        DateTimeInterface $now,
    ): void {
        $updated = NotificationAttempt::query()
            ->whereKey($attempt->id)
            ->where('claim_token', $attempt->claim_token)
            ->where('status', NotificationAttemptStatus::Processing->value)
            ->whereNull('result')
            ->update([
                'status' => NotificationAttemptStatus::Completed->value,
                'result' => NotificationAttemptResult::Failed->value,
                'completed_at' => $now,
                'failure_category' => $category->value,
                'result_code' => $code,
                'result_message' => $message,
                'updated_at' => $now,
            ]);

        if ($updated !== 1) {
            throw new RuntimeException('Transition de tentative impossible.');
        }
    }

    private function updateAttemptAsSucceeded(
        NotificationAttempt $attempt,
        string $providerReference,
        DateTimeInterface $now,
    ): void {
        $updated = NotificationAttempt::query()
            ->whereKey($attempt->id)
            ->where('claim_token', $attempt->claim_token)
            ->where('status', NotificationAttemptStatus::Processing->value)
            ->whereNull('result')
            ->update([
                'status' => NotificationAttemptStatus::Completed->value,
                'result' => NotificationAttemptResult::Succeeded->value,
                'completed_at' => $now,
                'failure_category' => null,
                'result_code' => null,
                'result_message' => null,
                'provider_reference' => $providerReference,
                'updated_at' => $now,
            ]);

        if ($updated !== 1) {
            throw new RuntimeException('Transition de tentative impossible.');
        }
    }

    private function updateDistributionAfterReconciliation(
        NotificationDistribution $distribution,
        NotificationAttempt $attempt,
        NotificationDistributionStatus $status,
        ?DateTimeInterface $nextAttemptAt,
        ?DateTimeInterface $processedAt,
        DateTimeInterface $now,
    ): void {
        $query = NotificationDistribution::query()
            ->whereKey($distribution->id)
            ->where('status', NotificationDistributionStatus::Processing->value)
            ->where('attempt_count', $attempt->attempt_number);

        if ($distribution->claim_token === null) {
            $query->whereNull('claim_token');
        } else {
            $query->where('claim_token', $distribution->claim_token);
        }

        $updated = $query->update([
            'status' => $status->value,
            'claim_token' => null,
            'next_attempt_at' => $nextAttemptAt,
            'processed_at' => $processedAt,
            'updated_at' => $now,
        ]);

        if ($updated !== 1) {
            throw new RuntimeException('Transition de distribution impossible.');
        }
    }

    private function recordReconciliation(
        NotificationDistribution $distribution,
        NotificationAttempt $attempt,
        string $reason,
        string $beforeStatus,
        string $afterStatus,
        NotificationReconciliationDecision $decision,
        string $justification,
        ?string $evidenceReference,
        ?DateTimeInterface $resolvedAt,
    ): void {
        NotificationReconciliation::query()->updateOrCreate(
            ['attempt_id' => $attempt->id],
            [
                'id' => (string) Str::uuid(),
                'distribution_id' => $distribution->id,
                'detected_at' => now(),
                'detected_reason' => $reason,
                'before_status' => $beforeStatus,
                'after_status' => $afterStatus,
                'decision' => $decision,
                'justification' => $justification,
                'evidence_reference' => $evidenceReference,
                'actor_type' => 'system',
                'actor_id' => 'notification-reconciliation',
                'resolved_at' => $resolvedAt,
            ],
        );
    }

    private function assertResolutionIsComplete(NotificationReconciliationResolution $resolution): void
    {
        if (
            trim($resolution->actorType) === ''
            || trim($resolution->actorId) === ''
            || trim($resolution->justification) === ''
        ) {
            throw new InvalidArgumentException('Une résolution doit conserver acteur et justification.');
        }

        if (
            $resolution->decision === NotificationReconciliationDecision::ConfirmedSucceeded
            && $this->nullableTrimmed($resolution->evidenceReference) === null
        ) {
            throw new InvalidArgumentException('Une preuve est requise pour confirmer un succès.');
        }

        if (
            in_array(
                $resolution->decision,
                [
                    NotificationReconciliationDecision::ConfirmedNotSentRetry,
                    NotificationReconciliationDecision::ConfirmedNotSentTerminal,
                ],
                true,
            )
        ) {
            if ($this->nullableTrimmed($resolution->evidenceReference) === null) {
                throw new InvalidArgumentException('Une preuve de non-envoi est requise.');
            }

            if (
                $this->nullableTrimmed($resolution->workerQuiescenceReference) === null
                || $resolution->workerQuiescenceConfirmedAt === null
            ) {
                throw new InvalidArgumentException(
                    'Une preuve de quiescence de l’ancien worker est requise.',
                );
            }
        }
    }

    private function nullableTrimmed(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function staleAfterSeconds(): int
    {
        return max(1, (int) config('notifications.reconciliation.stale_after_seconds', 600));
    }
}
