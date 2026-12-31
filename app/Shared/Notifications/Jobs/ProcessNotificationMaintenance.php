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
use RuntimeException;
use Throwable;

#[Tries(1)]
#[MaxExceptions(1)]
#[Timeout(60)]
final class ProcessNotificationMaintenance implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(NotificationMaintenanceService $maintenanceService): void
    {
        try {
            $maintenanceService->run();
        } catch (Throwable) {
            throw new RuntimeException(NotificationMaintenanceService::UNAVAILABLE_MESSAGE);
        }
    }
}
