<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Clients\ClientResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListClients extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
