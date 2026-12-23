<?php

use App\Providers\AppServiceProvider;
use App\Providers\DomainMigrationServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\EmployeePanelProvider;
use App\Shared\Audit\Providers\AuditServiceProvider;
use App\Shared\Authorization\Providers\AuthorizationServiceProvider;

return [
    AuditServiceProvider::class,
    AuthorizationServiceProvider::class,
    AppServiceProvider::class,
    AdminPanelProvider::class,
    EmployeePanelProvider::class,
    DomainMigrationServiceProvider::class,
];
