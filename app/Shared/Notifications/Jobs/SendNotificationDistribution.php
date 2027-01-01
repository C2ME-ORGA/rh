<?php

namespace App\Shared\Notifications\Jobs;

use App\Shared\Notifications\Services\NotificationDistributionProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;

#[Tries(1)]
#[MaxExceptions(1)]
#[Timeout(60)]
final class SendNotificationDistribution implements ShouldQueue, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly string $distributionId,
    ) {
        $this->afterCommit();
    }

    public function handle(NotificationDistributionProcessor $processor): void
    {
        $processor->process($this->distributionId);
    }
}
