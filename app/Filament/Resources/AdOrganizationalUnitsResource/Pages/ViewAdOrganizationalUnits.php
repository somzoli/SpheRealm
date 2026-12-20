<?php

namespace App\Filament\Resources\AdOrganizationalUnitsResource\Pages;

use App\Filament\Resources\AdOrganizationalUnitsResource;
use App\Filament\Support\AdActions;
use Filament\Resources\Pages\ViewRecord;

class ViewAdOrganizationalUnits extends ViewRecord
{
    protected static string $resource = AdOrganizationalUnitsResource::class;

    protected function getHeaderActions(): array
    {
        return AdActions::header((new AdActions)->forOu());
    }
}
