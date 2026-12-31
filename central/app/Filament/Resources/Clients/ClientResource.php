<?php

namespace App\Filament\Resources\Clients;

use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Models\Client;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Customers, assigned to servers; their logo goes on the servers' PDF reports (admins only, ClientPolicy). */
class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $modelLabel = 'client';

    protected static ?string $pluralModelLabel = 'clients';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|UnitEnum|null $navigationGroup = 'Réglages';

    protected static ?int $navigationSort = 79;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Nom')
                ->required()
                ->maxLength(120)
                ->unique(ignoreRecord: true)
                ->validationMessages(['unique' => 'Ce client existe déjà.']),
            FileUpload::make('logo_path')
                ->label('Logo')
                ->helperText('PNG ou JPEG, 1 Mo au plus : en tête des rapports PDF de ses serveurs.')
                ->image()
                ->acceptedFileTypes(['image/png', 'image/jpeg'])
                ->maxSize(1024)
                ->disk('local')
                ->directory('client-logos')
                ->visibility('private'),
            TextInput::make('rssi_name')->label('RSSI')->maxLength(120)->helperText('Nommé sur le rapport RSSI.'),
            TextInput::make('rssi_email')->label('E-mail du RSSI')->email()->maxLength(190),
            Textarea::make('notes')->label('Notes')->rows(3)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nom')->searchable()->sortable(),
                TextColumn::make('rssi_name')->label('RSSI')->description(fn (Client $record) => $record->rssi_email)->placeholder('—'),
                TextColumn::make('servers_count')->label('Serveurs')->counts('servers')->sortable(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            'edit' => EditClient::route('/{record}/edit'),
        ];
    }
}
