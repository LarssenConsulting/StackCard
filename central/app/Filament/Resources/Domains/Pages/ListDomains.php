<?php

namespace App\Filament\Resources\Domains\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Domains\DomainResource;
use Filament\Resources\Pages\ListRecords;

class ListDomains extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = DomainResource::class;
}
