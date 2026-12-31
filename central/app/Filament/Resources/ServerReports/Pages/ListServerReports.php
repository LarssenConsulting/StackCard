<?php

namespace App\Filament\Resources\ServerReports\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\ServerReports\ServerReportResource;
use Filament\Resources\Pages\ListRecords;

class ListServerReports extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = ServerReportResource::class;
}
