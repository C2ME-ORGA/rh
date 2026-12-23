<?php

namespace App\Shared\Audit\Filament\Resources\AuditActivities\Pages;

use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use Filament\Resources\Pages\ViewRecord;

class ViewAuditActivity extends ViewRecord
{
    protected static string $resource = AuditActivityResource::class;
}
