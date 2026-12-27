<?php

namespace App\Providers\Filament;

use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use App\Shared\Audit\Filament\Widgets\AuditAvailabilityWidget;
use App\Shared\Audit\Filament\Widgets\AuditRecentActivityWidget;
use App\Shared\Authorization\Filament\Resources\Permissions\PermissionResource;
use App\Shared\Authorization\Filament\Resources\Roles\RoleResource;
use App\Shared\Authorization\Filament\Resources\UserRoleAssignments\UserRoleAssignmentResource;
use App\Support\Filament\DomainComponentDiscovery;
use App\Support\Filament\Pages\AdminDashboard;
use App\Support\Filament\PanelAccess;
use App\Support\Filament\PanelDefaults;
use App\Support\Filament\Widgets\AdminActionsPlaceholder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = PanelDefaults::configure(
            $panel
                ->default()
                ->id(PanelAccess::ADMIN)
                ->path(PanelAccess::ADMIN),
        )
            ->pages([
                AdminDashboard::class,
            ])
            ->resources([
                RoleResource::class,
                PermissionResource::class,
                UserRoleAssignmentResource::class,
                AuditActivityResource::class,
            ])
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
                AdminActionsPlaceholder::class,
                AuditRecentActivityWidget::class,
                AuditAvailabilityWidget::class,
            ]);

        return app(DomainComponentDiscovery::class)->discover($panel);
    }
}
