<?php

namespace App\Filament\Resources\Tags\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Tags\TagResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTags extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = TagResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
