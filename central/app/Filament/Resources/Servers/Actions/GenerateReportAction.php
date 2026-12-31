<?php

namespace App\Filament\Resources\Servers\Actions;

use App\Actions\GenerateServerReports;
use App\Filament\Resources\Servers\RelationManagers\ReportsRelationManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\ServerReport;
use App\Support\DisplaySettings;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;

/** « Générer un rapport »: the client report, the RSSI report or both, for a period. Admins only. */
class GenerateReportAction
{
    public const PERIODS = ['30' => '30 derniers jours', '90' => '90 derniers jours', 'custom' => 'Dates choisies'];

    public static function make(): Action
    {
        return Action::make('generateReports')
            ->label('Générer un rapport')
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->visible(fn () => auth()->user()?->isAdmin() === true)
            ->modalHeading('Générer un rapport PDF')
            ->modalDescription('Le rapport client s’adresse à un dirigeant (langage clair) ; le rapport RSSI donne le détail technique. Les deux décrivent les faiblesses du serveur : partagez-les avec soin.')
            ->schema([
                CheckboxList::make('audiences')
                    ->label('Rapports')
                    ->options([
                        'client' => 'Rapport client (dirigeant, non technique)',
                        'rssi' => 'Rapport RSSI (détail technique et sécurité)',
                    ])
                    ->default(['client', 'rssi'])
                    ->required()
                    ->validationMessages(['required' => 'Choisissez au moins un rapport.']),
                Select::make('period')
                    ->label('Période couverte')
                    ->options(self::PERIODS)
                    ->default('30')
                    ->required()
                    ->live(),
                DatePicker::make('from')
                    ->label('Du')
                    ->native(false)
                    ->displayFormat(DisplaySettings::dateFormat())
                    ->visible(fn (Get $get) => $get('period') === 'custom')
                    ->required(fn (Get $get) => $get('period') === 'custom')
                    ->beforeOrEqual('today'),
                DatePicker::make('to')
                    ->label('Au (inclus)')
                    ->native(false)
                    ->displayFormat(DisplaySettings::dateFormat())
                    ->visible(fn (Get $get) => $get('period') === 'custom')
                    ->required(fn (Get $get) => $get('period') === 'custom')
                    ->afterOrEqual('from')
                    ->beforeOrEqual('today'),
            ])
            ->modalSubmitActionLabel('Générer')
            ->action(function (Server $record, array $data, GenerateServerReports $generate) {
                abort_unless(auth()->user()?->isAdmin() === true, 403);
                $today = now()->setTimezone(DisplaySettings::timezone())->startOfDay();
                [$from, $to] = ($data['period'] ?? '30') === 'custom'
                    ? [Carbon::parse($data['from']), Carbon::parse($data['to'])]
                    : [$today->copy()->subDays((int) $data['period'] - 1), $today];
                $reports = $generate($record, auth()->user(), $data['audiences'], $from, $to);

                Notification::make()
                    ->title(count($reports) > 1 ? count($reports).' rapports générés' : 'Rapport généré')
                    ->body(collect($reports)->map(fn (ServerReport $r) => ServerReport::AUDIENCES[$r->audience]['label'])->implode(' et '))
                    ->success()
                    ->actions([
                        Action::make('open')
                            ->label('Voir les rapports')
                            ->button()
                            ->url(ServerResource::getUrl('view', ['record' => $record, 'relation' => ServerResource::relationIndex(ReportsRelationManager::class)])),
                    ])
                    ->send();
            });
    }
}
