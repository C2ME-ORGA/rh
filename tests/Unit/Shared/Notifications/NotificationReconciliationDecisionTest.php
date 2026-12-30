<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use App\Shared\Notifications\Support\NotificationReconciliationDecision;
use PHPUnit\Framework\TestCase;

class NotificationReconciliationDecisionTest extends TestCase
{
    public function test_resilience_enums_expose_expected_closed_values(): void
    {
        $this->assertSame(
            ['succeeded', 'failed', 'uncertain'],
            array_map(
                static fn (NotificationAttemptResult $result): string => $result->value,
                NotificationAttemptResult::cases(),
            ),
        );

        $this->assertSame(
            ['temporary', 'definitive', 'internal', 'uncertain'],
            array_map(
                static fn (NotificationFailureCategory $category): string => $category->value,
                NotificationFailureCategory::cases(),
            ),
        );

        $this->assertSame(
            [
                'unresolved',
                'confirmed_succeeded',
                'confirmed_not_sent_retry',
                'confirmed_not_sent_terminal',
                'keep_uncertain',
            ],
            array_map(
                static fn (NotificationReconciliationDecision $decision): string => $decision->value,
                NotificationReconciliationDecision::cases(),
            ),
        );
    }
}
