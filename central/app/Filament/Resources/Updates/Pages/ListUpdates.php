<?php

namespace App\Filament\Resources\Updates\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Updates\UpdateResource;
use Filament\Resources\Pages\ListRecords;

class ListUpdates extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = UpdateResource::class;
}
