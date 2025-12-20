<?php

namespace App\Filament\Resources\UsersResource\Pages;

use Filament\Actions\CreateAction;
use App\Filament\Resources\UsersResource;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManageUsers extends ManageRecords
{
    protected static string $resource = UsersResource::class;

    protected function getHeaderActions(): array
    {
        return [
            //CreateAction::make(),
        ];
    }
}
