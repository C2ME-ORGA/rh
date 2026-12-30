<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use PHPUnit\Framework\TestCase;

class NotificationEnumsTest extends TestCase
{
    public function test_public_channels_are_neutral_and_never_expose_laravel_channel_names(): void
    {
        $values = array_map(
            static fn (NotificationChannel $channel): string => $channel->value,
            NotificationChannel::cases(),
        );

        $this->assertSame(['internal', 'email'], $values);
        $this->assertNotContains('database', $values);
        $this->assertNotContains('mail', $values);
    }

    public function test_distribution_statuses_match_contract_states(): void
    {
        $this->assertSame(
            ['planned', 'processing', 'succeeded', 'retry_pending', 'definitive_failed', 'uncertain'],
            array_map(
                static fn (NotificationDistributionStatus $status): string => $status->value,
                NotificationDistributionStatus::cases(),
            ),
        );
    }

    public function test_request_outcomes_distinguish_acceptance_from_existing_request(): void
    {
        $this->assertSame(
            ['accepted', 'existing'],
            array_map(
                static fn (NotificationRequestOutcome $outcome): string => $outcome->value,
                NotificationRequestOutcome::cases(),
            ),
        );
    }
}
