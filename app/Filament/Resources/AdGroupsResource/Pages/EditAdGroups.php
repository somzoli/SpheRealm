<?php

namespace App\Filament\Resources\AdGroupsResource\Pages;

use Filament\Actions\DeleteAction;
use App\Filament\Resources\AdGroupsResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditAdGroups extends EditRecord
{
    protected static string $resource = AdGroupsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
