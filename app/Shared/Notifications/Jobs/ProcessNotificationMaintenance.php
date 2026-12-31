<?php

namespace App\Shared\Notifications\Jobs;

use App\Shared\Notifications\Services\NotificationMaintenanceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;

#[Tries(1)]
#[MaxExceptions(1)]
#[Timeout(60)]
final class ProcessNotificationMaintenance implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(NotificationMaintenanceService $maintenanceService): void
    {
        $maintenanceService->run();
    }
}
