<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationExecutionPhase;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationFailureClassification;
use App\Shared\Notifications\Support\NotificationProcessingException;
use DateTimeImmutable;
use DateTimeInterface;
use RuntimeException;
use Throwable;

/**
 * Orchestre la revendication, le fencing, l'exécution et la finalisation.
 */
final class NotificationDistributionProcessor
{
    public function __construct(
        private readonly NotificationDistributionClaimer $claimer,
        private readonly NotificationPayloadLoader $payloadLoader,
        private readonly NotificationDistributionExecutionGuard $executionGuard,
        private readonly NotificationChannelExecutor $channelExecutor,
        private readonly NotificationDistributionFinalizer $finalizer,
        private readonly NotificationFailureClassifier $classifier,
        private readonly NotificationRetryPolicy $retryPolicy,
        private readonly NotificationDistributionScheduler $scheduler,
    ) {}

    public function process(string $distributionId): void
    {
        $claim = $this->claimer->claim($distributionId);

        if (! $claim instanceof NotificationDistributionClaim) {
            return;
        }

        try {
            $payload = $this->payloadLoader->load($claim);
            $prepared = $this->channelExecutor->prepare($payload);
        } catch (Throwable $exception) {
            $classification = $this->classifier->classify(
                $exception,
                NotificationExecutionPhase::BeforeExecution,
            );
            $this->handleBeforeExecutionFailure($claim, $classification);

            return;
        }

        if (! $this->executionGuard->markExecutionStarted($claim)) {
            return;
        }

        try {
            $executionResult = $this->channelExecutor->execute($claim, $prepared);
        } catch (NotificationProcessingException $exception) {
            if ($exception->failureCode === NotificationProcessingException::CODE_EXECUTION_FENCED) {
                return;
            }

            $classification = $this->classifier->classify(
                $exception,
                NotificationExecutionPhase::DuringChannelExecution,
            );
            $this->handleChannelFailure($claim, $classification);

            return;
        } catch (Throwable $exception) {
            $classification = $this->classifier->classify(
                $exception,
                NotificationExecutionPhase::DuringChannelExecution,
            );
            $this->handleChannelFailure($claim, $classification);

            return;
        }

        $this->finalizer->markSucceeded(
            $claim,
            $executionResult->providerReference,
        );
    }

    private function handleBeforeExecutionFailure(
        NotificationDistributionClaim $claim,
        NotificationFailureClassification $classification,
    ): void {
        if ($classification->category === NotificationFailureCategory::Uncertain) {
            $this->finalizer->markUncertain($claim, $classification->code, $classification->message);

            return;
        }

        if (
            $classification->category === NotificationFailureCategory::Internal
            && ! $classification->retryable
        ) {
            $this->finalizer->markFailed($claim, $classification, null);

            return;
        }

        if ($classification->category === NotificationFailureCategory::Definitive) {
            $this->finalizer->markFailed($claim, $classification, null);

            return;
        }

        $nextAttemptAt = $this->nextAttemptAt($claim);
        $this->finalizer->markFailed($claim, $classification, $nextAttemptAt);

        if ($nextAttemptAt !== null) {
            $this->scheduleRetry($claim->distributionId, $nextAttemptAt);
        }
    }

    private function handleChannelFailure(
        NotificationDistributionClaim $claim,
        NotificationFailureClassification $classification,
    ): void {
        if ($classification->category === NotificationFailureCategory::Temporary) {
            $nextAttemptAt = $this->nextAttemptAt($claim);
            $this->finalizer->markFailed($claim, $classification, $nextAttemptAt);

            if ($nextAttemptAt !== null) {
                $this->scheduleRetry($claim->distributionId, $nextAttemptAt);
            }

            return;
        }

        if ($classification->category === NotificationFailureCategory::Definitive) {
            $this->finalizer->markFailed($claim, $classification, null);

            return;
        }

        // Après le marqueur d'exécution, toute erreur non structurée ou
        // interne est considérée comme ambiguë : aucun renvoi automatique.
        $this->finalizer->markUncertain(
            $claim,
            $classification->code,
            $classification->message,
        );
    }

    private function nextAttemptAt(NotificationDistributionClaim $claim): ?DateTimeImmutable
    {
        return $this->retryPolicy->nextAttemptAt(
            $claim->distributionId,
            $claim->attemptNumber,
            $claim->distributionCreatedAt,
            now(),
        );
    }

    private function scheduleRetry(string $distributionId, DateTimeInterface $nextAttemptAt): void
    {
        try {
            $this->scheduler->scheduleRetry($distributionId, $nextAttemptAt);
        } catch (Throwable) {
            throw new RuntimeException('La programmation de la notification a échoué.');
        }
    }
}
