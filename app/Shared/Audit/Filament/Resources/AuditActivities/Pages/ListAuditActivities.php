<?php

namespace App\Shared\Audit\Filament\Resources\AuditActivities\Pages;

use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use Filament\Resources\Pages\ListRecords;

class ListAuditActivities extends ListRecords
{
    protected static string $resource = AuditActivityResource::class;
}
