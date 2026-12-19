<?php

namespace App\Filament\Resources\AdUsersResource\Pages;

use App\Filament\Resources\AdUsersResource;
use App\Filament\Support\AdActions;
use Filament\Resources\Pages\ListRecords;

class ListAdUsers extends ListRecords
{
    protected static string $resource = AdUsersResource::class;

    protected function getHeaderActions(): array
    {
        return [
            (new AdActions)->refresh(),
        ];
    }
}
