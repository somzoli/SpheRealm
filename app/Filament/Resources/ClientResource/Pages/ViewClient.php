<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use Filament\Resources\Pages\ViewRecord;

class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ClientResource::remoteControlAction(),
            ClientResource::agentDataAction(),
            ClientResource::connectAction(),
            ClientResource::editAction(),
            ClientResource::deleteAction(),
        ];
    }
}
