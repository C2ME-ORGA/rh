<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
use Illuminate\Support\Facades\DB;

final class IdempotencyConcurrencyTest extends ConcurrencyTestCase
{
    public function test_c04_one_hundred_identical_registration_calls_share_one_persisted_request(): void
    {
        $operationsPerRepetition = 100;

        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $orchestrator = $this->newScenario('C-04');
            $workerCount = min($this->concurrencyProfile->workers, $operationsPerRepetition);
            $workerIds = array_map(
                static fn (int $worker): string => sprintf('registry-%02d', $worker),
                range(1, $workerCount),
            );
            $scenarioId = $orchestrator->context->scenarioId;
            $idempotencyKey = 'concurrency-'.$scenarioId;
            $workers = [];
            $baseIterations = intdiv($operationsPerRepetition, $workerCount);
            $extraIterations = $operationsPerRepetition % $workerCount;

            foreach ($workerIds as $index => $workerId) {
                $workers[] = [
                    'worker_id' => $workerId,
                    'operation' => 'register_idempotency',
                    'parameters' => [
                        'iterations' => $baseIterations + ($index < $extraIterations ? 1 : 0),
                        'idempotency_key' => $idempotencyKey,
                        'user_id' => 91001,
                        'variant' => 'same',
                    ],
                ];
            }

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c04');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $workerCount);
                $this->assertWorkersExitedSuccessfully($results);

                $requestIds = [];
                $outcomes = [];
                $completedOperations = 0;
                $workersWithoutDivergence = true;

                foreach ($results as $result) {
                    $requestId = $result->data['request_id'] ?? null;

                    if (is_string($requestId)) {
                        $requestIds[$requestId] = true;
                    }

                    $workersWithoutDivergence = $workersWithoutDivergence
                        && ($result->data['distinct_request_ids'] ?? 0) === 1;
                    $completedOperations += (int) ($result->data['iterations'] ?? 0);

                    foreach (($result->data['outcomes'] ?? []) as $outcome => $count) {
                        $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + (int) $count;
                    }
                }

                $counts = $this->notificationCounts();
                $sameRequestReturned = count($requestIds) === 1;
                $oneAcceptedAndRestExisting = ($outcomes['accepted'] ?? 0) === 1
                    && ($outcomes['existing'] ?? 0) === $operationsPerRepetition - 1;
                $oneDistributionPerScenario = $counts['distributions'] === $repetition;
                $invariants = [
                    'all_workers_return_one_shared_request_id' => $sameRequestReturned
                        && $workersWithoutDivergence,
                    'exactly_one_new_request_and_all_others_existing' => $oneAcceptedAndRestExisting,
                    'no_duplicate_distribution_or_attempt' => $counts['distributions'] === $repetition
                        && $counts['attempts'] === 0,
                    'operation_volume_is_one_hundred' => $completedOperations === $operationsPerRepetition,
                ];

                $orchestrator->report(
                    [
                        ...$counts,
                        'operations' => $completedOperations,
                        'worker_count' => $workerCount,
                        'distinct_returned_request_ids' => count($requestIds),
                        'accepted' => $outcomes['accepted'] ?? 0,
                        'existing' => $outcomes['existing'] ?? 0,
                    ],
                    $invariants,
                    $repetition,
                );

                $this->assertSame($operationsPerRepetition, $completedOperations);
                $this->assertTrue($sameRequestReturned);
                $this->assertTrue($workersWithoutDivergence);
                $this->assertTrue($oneAcceptedAndRestExisting);
                $this->assertSame($repetition, $counts['requests']);
                $this->assertTrue($oneDistributionPerScenario);
                $this->assertSame(0, $counts['attempts']);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c05_same_key_with_two_fingerprints_keeps_one_payload_and_reports_conflicts(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $orchestrator = $this->newScenario('C-05');
            $workerCount = $this->concurrencyProfile->workers;
            $workerIds = array_map(
                static fn (int $worker): string => sprintf('fingerprint-%02d', $worker),
                range(1, $workerCount),
            );
            $idempotencyKey = 'conflict-'.$orchestrator->context->scenarioId;
            $workers = [];
            $variantsByWorker = [];

            foreach ($workerIds as $index => $workerId) {
                $variant = $index % 2 === 0 ? 'A' : 'B';
                $variantsByWorker[$workerId] = $variant;
                $workers[] = [
                    'worker_id' => $workerId,
                    'operation' => 'register_idempotency',
                    'parameters' => [
                        'iterations' => 1,
                        'idempotency_key' => $idempotencyKey,
                        'user_id' => 91002,
                        'variant' => $variant,
                    ],
                ];
            }

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c05');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $workerCount);
                $this->assertWorkersExitedSuccessfully($results);

                $variantOutcomes = ['A' => [], 'B' => []];

                foreach ($results as $workerId => $result) {
                    $variant = $result->data['variant'] ?? null;
                    $this->assertSame($variantsByWorker[$workerId], $variant);
                    $this->assertContains($variant, ['A', 'B']);
                    $variantOutcomes[$variant][] = $result->data;
                }

                $acceptedVariants = [];
                $conflictCount = 0;
                $existingCount = 0;

                foreach ($variantOutcomes as $variant => $outcomes) {
                    foreach ($outcomes as $outcome) {
                        $conflictCount += (int) ($outcome['conflicts'] ?? 0);
                        $existingCount += (int) (($outcome['outcomes']['existing'] ?? 0));

                        if (($outcome['outcomes']['accepted'] ?? 0) === 1) {
                            $acceptedVariants[] = $variant;
                        }
                    }
                }

                $counts = $this->notificationCounts();
                $requestA = $this->idempotencyRequest($idempotencyKey, 'A');
                $requestB = $this->idempotencyRequest($idempotencyKey, 'B');
                $expectedFingerprintA = app(NotificationRequestFingerprint::class)->forRequest($requestA);
                $expectedFingerprintB = app(NotificationRequestFingerprint::class)->forRequest($requestB);
                $idempotencyKeyHash = app(NotificationKeyRing::class)
                    ->current()
                    ->idempotencyKeyHash($idempotencyKey);
                $stored = DB::table('notification_requests')
                    ->where('idempotency_key_hash', $idempotencyKeyHash)
                    ->whereIn('fingerprint', [$expectedFingerprintA, $expectedFingerprintB])
                    ->first();
                $storedFingerprint = is_object($stored) ? $stored->fingerprint : null;
                $storedVariant = $storedFingerprint === $expectedFingerprintA
                    ? 'A'
                    : ($storedFingerprint === $expectedFingerprintB ? 'B' : null);
                $payload = is_object($stored)
                    ? app(NotificationPayloadCipher::class)->decrypt($stored->content_payload)
                    : [];
                $payloadMatchesStoredFingerprint = is_array($payload)
                    && ($payload['title'] ?? null) === (
                        $storedVariant === 'A' ? 'Concurrency variant A' : 'Concurrency variant B'
                    );
                $expectedAcceptedVariant = $acceptedVariants[0] ?? null;
                $winnerGroup = $variantOutcomes[$storedVariant ?? 'A'];
                $expectedConflictCount = $workerCount - count($winnerGroup);
                $invariants = [
                    'only_one_fingerprint_was_persisted' => $storedVariant !== null,
                    'incompatible_fingerprints_conflicted' => $conflictCount === $expectedConflictCount
                        && $conflictCount > 0,
                    'existing_payload_was_not_replaced' => $payloadMatchesStoredFingerprint
                        && $storedVariant === $expectedAcceptedVariant,
                    'request_and_distribution_are_unique' => $counts['requests'] === $repetition
                        && $counts['distributions'] === $repetition
                        && $counts['attempts'] === 0,
                ];

                $orchestrator->report(
                    [
                        ...$counts,
                        'operations' => $workerCount,
                        'fingerprints_observed' => 2,
                        'conflicts' => $conflictCount,
                        'existing_same_fingerprint' => $existingCount,
                        'persisted_variant' => $storedVariant,
                    ],
                    $invariants,
                    $repetition,
                );

                $this->assertSame($repetition, $counts['requests']);
                $this->assertSame($repetition, $counts['distributions']);
                $this->assertSame(0, $counts['attempts']);
                $this->assertNotNull($storedVariant);
                $this->assertSame($expectedAcceptedVariant, $storedVariant);
                $this->assertTrue($payloadMatchesStoredFingerprint);
                $this->assertGreaterThan(0, $conflictCount);
                $this->assertSame($expectedConflictCount, $conflictCount);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    private function idempotencyRequest(string $key, string $variant): NotificationRequestData
    {
        return new NotificationRequestData(
            producer: new NotificationProducerData('employees'),
            idempotencyKey: $key,
            notificationType: 'employees.concurrency_probe',
            recipient: new NotificationRecipientData(91002),
            channels: [NotificationChannel::Internal],
            content: new NotificationContentData(
                title: $variant === 'A' ? 'Concurrency variant A' : 'Concurrency variant B',
                body: 'Synthetic concurrency verification payload.',
            ),
        );
    }
}
