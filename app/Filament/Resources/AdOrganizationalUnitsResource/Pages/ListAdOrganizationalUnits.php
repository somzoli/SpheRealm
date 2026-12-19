<?php

namespace App\Filament\Resources\AdOrganizationalUnitsResource\Pages;

use App\Filament\Resources\AdOrganizationalUnitsResource;
use App\Filament\Support\AdActions;
use Filament\Resources\Pages\ListRecords;

class ListAdOrganizationalUnits extends ListRecords
{
    protected static string $resource = AdOrganizationalUnitsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            (new AdActions)->refresh(),
        ];
    }
}
