<?php

namespace App\Shared\Audit\Providers;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Services\SpatieAuditLogger;
use App\Shared\Audit\Support\AuditContext;
use Illuminate\Support\ServiceProvider;

final class AuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AuditContext::class);
        $this->app->bind(AuditLogger::class, SpatieAuditLogger::class);
    }
}
