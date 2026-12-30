<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Services\NotificationRetryPolicy;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class NotificationRetryPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('notifications.retry', [
            'max_attempts' => 8,
            'base_delay_seconds' => 60,
            'multiplier' => 2,
            'max_delay_seconds' => 3600,
            'jitter_ratio' => 0.25,
            'max_age_seconds' => 86400,
        ]);
    }

    public function test_delays_follow_bounded_exponential_policy_and_are_deterministic(): void
    {
        $policy = new NotificationRetryPolicy;
        $expectedBase = [60, 120, 240, 480, 960, 1920, 3600];

        foreach ($expectedBase as $index => $base) {
            $attempt = $index + 1;
            $first = $policy->delayForAttempt('distribution-a', $attempt);
            $second = $policy->delayForAttempt('distribution-a', $attempt);

            $this->assertSame($first, $second);
            $this->assertGreaterThanOrEqual($base, $first);
            $this->assertLessThanOrEqual(min(3600, (int) ceil($base * 1.25)), $first);
        }

        $this->assertNotSame(
            $policy->delayForAttempt('distribution-a', 1),
            $policy->delayForAttempt('distribution-b', 1),
        );
    }

    public function test_next_attempt_respects_max_attempts_and_max_age(): void
    {
        $policy = new NotificationRetryPolicy;
        $created = CarbonImmutable::parse('2026-01-01 00:00:00');
        $now = $created->addSecond();

        $this->assertNotNull($policy->nextAttemptAt('distribution-a', 1, $created, $now));
        $this->assertNull($policy->nextAttemptAt('distribution-a', 8, $created, $now));
        $this->assertTrue($policy->canScheduleAttempt(7, $created, $now));
        $this->assertFalse($policy->canScheduleAttempt(8, $created, $now));

        $veryLate = $created->addSeconds(86400);
        $this->assertNull($policy->nextAttemptAt('distribution-a', 1, $created, $veryLate));

        $almostExpired = $created->addSeconds(86370);
        $this->assertNull($policy->nextAttemptAt('distribution-a', 1, $created, $almostExpired));
    }
}
