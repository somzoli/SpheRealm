<?php

namespace App\Filament\Resources\AdUsersResource\Pages;

use App\Filament\Resources\AdUsersResource;
use App\Filament\Support\AdActions;
use Filament\Resources\Pages\ViewRecord;

class ViewAdUser extends ViewRecord
{
    protected static string $resource = AdUsersResource::class;

    protected function getHeaderActions(): array
    {
        return AdActions::header((new AdActions)->forUser());
    }
}
