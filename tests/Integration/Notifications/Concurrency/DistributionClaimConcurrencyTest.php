<?php

namespace Tests\Integration\Notifications\Concurrency;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use Illuminate\Support\Facades\DB;

final class DistributionClaimConcurrencyTest extends ConcurrencyTestCase
{
    public function test_c01_two_processes_race_for_the_same_distribution(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $orchestrator = $this->newScenario('C-01');
            $workers = $this->workerSpecs(
                ['claim-a', 'claim-b'],
                'claim',
                ['distribution_id' => $distributionId],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c01');
                $results = $orchestrator->collect(['claim-a', 'claim-b']);
                $this->assertIndependentConnections($results, 2);
                $this->assertWorkersExitedSuccessfully($results);

                $accepted = array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'claimed',
                );
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempts = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->orderBy('attempt_number')
                    ->get();
                $attempt = $attempts->first();

                $invariants = [
                    'exactly_one_claim' => count($accepted) === 1,
                    'one_active_distribution_owner' => $distribution?->status === 'processing'
                        && is_string($distribution?->claim_token),
                    'one_attempt_number_one' => $attempts->count() === 1
                        && (int) $attempt?->attempt_number === 1,
                    'claim_token_matches_attempt' => is_string($distribution?->claim_token)
                        && is_string($attempt?->claim_token)
                        && hash_equals($distribution->claim_token, $attempt->claim_token),
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attempts->count(),
                        'accepted_claims' => count($accepted),
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertSame(1, count($accepted));
                $this->assertSame(1, $attempts->count());
                $this->assertSame(1, (int) $distribution?->attempt_count);
                $this->assertSame(
                    NotificationDistributionStatus::Processing->value,
                    $distribution?->status,
                );
                $this->assertSame($distribution?->claim_token, $attempt?->claim_token);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c02_ten_processes_race_for_the_same_distribution(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionId = $this->createPlannedDistribution();
            $workerIds = array_map(
                static fn (int $worker): string => sprintf('worker-%02d', $worker),
                range(1, 10),
            );
            $orchestrator = $this->newScenario('C-02');
            $workers = $this->workerSpecs(
                $workerIds,
                'claim',
                ['distribution_id' => $distributionId],
            );

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c02');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, 10);
                $this->assertWorkersExitedSuccessfully($results);

                $accepted = array_filter(
                    $results,
                    static fn ($result): bool => $result->result === 'claimed',
                );
                $distribution = DB::table('notification_distributions')
                    ->where('id', $distributionId)
                    ->first();
                $attempts = DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->orderBy('attempt_number')
                    ->get();
                $attemptNumbers = $attempts
                    ->pluck('attempt_number')
                    ->map(static fn (mixed $number): int => (int) $number)
                    ->all();

                $invariants = [
                    'exactly_one_claim' => count($accepted) === 1,
                    'exactly_one_active_attempt' => $attempts->count() === 1
                        && $attempts->first()?->status === 'processing',
                    'attempt_numbers_unique_and_contiguous' => $attemptNumbers === [1],
                    'distribution_counter_matches_attempt' => (int) $distribution?->attempt_count === 1
                        && count($attemptNumbers) === 1,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        'requests' => 1,
                        'distributions' => 1,
                        'attempts' => $attempts->count(),
                        'accepted_claims' => count($accepted),
                        'final_status' => $distribution?->status,
                    ],
                    $invariants,
                );

                $this->assertSame(1, count($accepted));
                $this->assertSame([1], $attemptNumbers);
                $this->assertSame(1, (int) $distribution?->attempt_count);
                $this->assertSame('processing', $distribution?->status);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }

    public function test_c03_twenty_distinct_distributions_are_claimed_without_crossing_ids(): void
    {
        for ($repetition = 1; $repetition <= $this->concurrencyProfile->repetitions; $repetition++) {
            $distributionCount = $this->concurrencyProfile->distributions;
            $distributionIds = [];

            for ($index = 1; $index <= $distributionCount; $index++) {
                $distributionIds[] = $this->createPlannedDistribution();
            }

            $workerIds = array_map(
                static fn (int $worker): string => sprintf('distribution-%03d', $worker),
                range(1, $distributionCount),
            );
            $orchestrator = $this->newScenario('C-03');
            $workers = [];

            foreach ($workerIds as $index => $workerId) {
                $workers[] = [
                    'worker_id' => $workerId,
                    'operation' => 'claim',
                    'parameters' => ['distribution_id' => $distributionIds[$index]],
                ];
            }

            try {
                $this->startSynchronized($orchestrator, $workers, 'start-c03');
                $results = $orchestrator->collect($workerIds);
                $this->assertIndependentConnections($results, $distributionCount);
                $this->assertWorkersExitedSuccessfully($results);

                $claimedIds = [];
                foreach ($results as $result) {
                    $this->assertSame('claimed', $result->result);
                    $claimedIds[] = $result->data['distribution_id'] ?? null;
                }

                $distributionRows = DB::table('notification_distributions')
                    ->whereIn('id', $distributionIds)
                    ->orderBy('id')
                    ->get();
                $attemptRows = DB::table('notification_attempts')
                    ->whereIn('distribution_id', $distributionIds)
                    ->orderBy('distribution_id')
                    ->get();
                $allDistributionIdsMatched = count(array_diff($distributionIds, $claimedIds)) === 0
                    && count(array_diff($claimedIds, $distributionIds)) === 0;
                $oneAttemptPerDistribution = $attemptRows->count() === $distributionCount
                    && $attemptRows->pluck('distribution_id')->unique()->count() === $distributionCount;
                $allStatesCoherent = $distributionRows->every(
                    static fn ($row): bool => $row->status === 'processing'
                        && (int) $row->attempt_count === 1
                        && is_string($row->claim_token),
                ) && $attemptRows->every(
                    static fn ($row): bool => $row->status === 'processing'
                        && (int) $row->attempt_number === 1,
                );
                $counts = $this->notificationCounts();
                $invariants = [
                    'all_claimed_ids_match_inputs' => $allDistributionIdsMatched,
                    'one_attempt_per_distribution' => $oneAttemptPerDistribution,
                    'all_distribution_and_attempt_states_coherent' => $allStatesCoherent,
                    'request_distribution_attempt_counts_match' => $counts['requests'] === $distributionCount * $repetition
                        && $counts['distributions'] === $distributionCount * $repetition
                        && $counts['attempts'] === $distributionCount * $repetition,
                ];

                $this->reportScenario(
                    $orchestrator,
                    $repetition,
                    [
                        ...$counts,
                        'distinct_claimed_distributions' => count(array_unique($claimedIds)),
                        'requested_distributions' => $distributionCount,
                    ],
                    $invariants,
                );

                $this->assertTrue($allDistributionIdsMatched);
                $this->assertTrue($oneAttemptPerDistribution);
                $this->assertTrue($allStatesCoherent);
                $this->assertSame($distributionCount * $repetition, $counts['requests']);
                $this->assertSame($distributionCount * $repetition, $counts['distributions']);
                $this->assertSame($distributionCount * $repetition, $counts['attempts']);
            } finally {
                $this->finishScenario($orchestrator);
            }
        }
    }
}
