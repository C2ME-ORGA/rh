<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Alerts\AuditAlertGuard;
use Tests\TestCase;

class AuditAlertGuardTest extends TestCase
{
    public function test_nested_alert_dispatch_is_refused_until_the_outer_dispatch_finishes(): void
    {
        $guard = new AuditAlertGuard;
        $innerCalled = false;
        $innerResult = null;

        $outerResult = $guard->run(function () use ($guard, &$innerCalled, &$innerResult): string {
            $this->assertTrue($guard->isActive());

            $innerResult = $guard->run(function () use (&$innerCalled): string {
                $innerCalled = true;

                return 'inner';
            });

            return 'outer';
        });

        $this->assertSame('outer', $outerResult);
        $this->assertFalse($innerCalled);
        $this->assertFalse($innerResult);
        $this->assertFalse($guard->isActive());
    }

    public function test_guard_is_released_after_an_exception(): void
    {
        $guard = new AuditAlertGuard;

        try {
            $guard->run(function (): never {
                throw new \RuntimeException('Notification failure');
            });
        } catch (\RuntimeException) {
            // Expected for the test.
        }

        $this->assertFalse($guard->isActive());
        $this->assertSame('next', $guard->run(fn (): string => 'next'));
    }
}
