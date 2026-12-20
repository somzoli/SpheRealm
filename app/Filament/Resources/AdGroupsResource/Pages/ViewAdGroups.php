<?php

namespace App\Filament\Resources\AdGroupsResource\Pages;

use App\Filament\Resources\AdGroupsResource;
use App\Filament\Support\AdActions;
use Filament\Resources\Pages\ViewRecord;

class ViewAdGroups extends ViewRecord
{
    protected static string $resource = AdGroupsResource::class;

    protected function getHeaderActions(): array
    {
        return AdActions::header((new AdActions)->forGroup());
    }
}
