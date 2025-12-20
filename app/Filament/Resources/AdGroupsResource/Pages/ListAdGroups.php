<?php

namespace App\Filament\Resources\AdGroupsResource\Pages;

use Filament\Actions\CreateAction;
use App\Filament\Resources\AdGroupsResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAdGroups extends ListRecords
{
    protected static string $resource = AdGroupsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            //CreateAction::make(),
        ];
    }
}
