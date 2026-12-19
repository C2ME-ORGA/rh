<?php

use App\Providers\AppServiceProvider;
use App\Providers\DomainMigrationServiceProvider;
use App\Providers\Filament\AdminPanelProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    DomainMigrationServiceProvider::class,
];
