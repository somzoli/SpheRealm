<?php

namespace App\Filament\Resources\AdUsersResource\Pages;

use Filament\Actions\CreateAction;
use App\Filament\Resources\AdUsersResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAdUsers extends ListRecords
{
    protected static string $resource = AdUsersResource::class;

    protected function getHeaderActions(): array
    {
        return [
            //CreateAction::make(),
        ];
    }
}
