<?php

namespace App\Filament\Resources\Sites\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Sites\SiteResource;
use Filament\Resources\Pages\ListRecords;

class ListSites extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = SiteResource::class;
}
