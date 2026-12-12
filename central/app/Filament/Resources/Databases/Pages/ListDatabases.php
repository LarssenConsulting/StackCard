<?php

namespace App\Filament\Resources\Databases\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Databases\DatabaseResource;
use Filament\Resources\Pages\ListRecords;

class ListDatabases extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = DatabaseResource::class;
}
