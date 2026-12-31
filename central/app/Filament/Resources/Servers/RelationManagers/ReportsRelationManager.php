<?php

namespace App\Filament\Resources\Servers\RelationManagers;

use App\Filament\Resources\ServerReports\ServerReportResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** « Rapports » tab: the PDF reports generated for this server (admins only), with download and delete. */
class ReportsRelationManager extends RelationManager
{
    protected static string $relationship = 'reports';

    protected static ?string $title = 'Rapports';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->isAdmin() === true;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return ServerReportResource::reportsTable($table, withServer: false)
            ->emptyStateDescription('« Générer un rapport », en haut de la fiche, crée le rapport client, le rapport RSSI ou les deux.');
    }
}
