<?php

use App\Shared\Audit\Http\Middleware\AssignAuditCorrelationId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withEvents(discover: [
        app_path('Listeners'),
        str_replace('\\', '/', app_path('Domains')).'/*/Listeners',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AssignAuditCorrelationId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
