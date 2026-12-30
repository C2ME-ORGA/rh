<?php

use App\Providers\AppServiceProvider;
use App\Providers\DomainMigrationServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\EmployeePanelProvider;
use App\Shared\Audit\Providers\AuditServiceProvider;
use App\Shared\Authentication\Providers\AuthenticationServiceProvider;
use App\Shared\Authorization\Providers\AuthorizationServiceProvider;
use App\Shared\Notifications\Providers\NotificationServiceProvider;

return [
    AuditServiceProvider::class,
    AuthenticationServiceProvider::class,
    AuthorizationServiceProvider::class,
    NotificationServiceProvider::class,
    AppServiceProvider::class,
    AdminPanelProvider::class,
    EmployeePanelProvider::class,
    DomainMigrationServiceProvider::class,
];
