<?php

namespace App\Filament\Resources\ServerReports;

use App\Filament\Resources\ServerReports\Pages\ListServerReports;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\ServerReport;
use App\Support\DisplaySettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;

/** Every PDF report generated, all servers (admins only, ServerReportPolicy): download and delete. */
class ServerReportResource extends Resource
{
    protected static ?string $model = ServerReport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $modelLabel = 'rapport';

    protected static ?string $pluralModelLabel = 'rapports';

    protected static ?string $navigationLabel = 'Rapports';

    protected static ?int $navigationSort = 6;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return self::reportsTable($table, withServer: true);
    }

    /** Shared with the server sheet's « Rapports » tab. */
    public static function reportsTable(Table $table, bool $withServer): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('Aucun rapport')
            ->emptyStateIcon('heroicon-o-document-text')
            ->columns(array_values(array_filter([
                TextColumn::make('created_at')->label('Généré le')->dateTime()->sortable()
                    ->description(fn (ServerReport $record) => $record->user?->name),
                $withServer ? TextColumn::make('server.name')->label('Serveur')->searchable()->sortable()
                    ->url(fn (ServerReport $record) => ServerResource::getUrl('view', ['record' => $record->server_id])) : null,
                $withServer ? TextColumn::make('server.client.name')->label('Client')->placeholder('—') : null,
                TextColumn::make('audience')->label('Rapport')->badge()
                    ->formatStateUsing(fn (string $state) => ServerReport::AUDIENCES[$state]['short'] ?? $state)
                    ->color(fn (string $state) => ServerReport::AUDIENCES[$state]['color'] ?? 'gray'),
                TextColumn::make('period_from')->label('Période')
                    ->state(fn (ServerReport $record) => 'du '.$record->period_from->format(DisplaySettings::dateFormat())
                        .' au '.$record->period_to->format(DisplaySettings::dateFormat())),
                TextColumn::make('size')->label('Taille')
                    ->formatStateUsing(fn (int $state) => number_format($state / 1024, 0, ',', ' ').' Kio'),
            ])))
            ->filters($withServer ? [
                SelectFilter::make('audience')->label('Rapport')->options(collect(ServerReport::AUDIENCES)->map->label->all()),
                SelectFilter::make('server')->label('Serveur')->relationship('server', 'name')->searchable()->preload(),
            ] : [])
            ->recordActions([
                Action::make('download')
                    ->label('Télécharger')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(function (ServerReport $record) {
                        abort_unless(auth()->user()?->isAdmin() === true && Storage::disk('local')->exists($record->path), 404);

                        return response()->streamDownload(fn () => print (Storage::disk('local')->get($record->path)),
                            $record->downloadName(), ['Content-Type' => 'application/pdf']);
                    }),
                DeleteAction::make()->modalHeading('Supprimer ce rapport ?')->modalDescription('Le fichier PDF est effacé définitivement.'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListServerReports::route('/')];
    }
}
