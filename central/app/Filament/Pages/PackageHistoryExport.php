<?php

namespace App\Filament\Pages;

use App\Models\PackageChange;
use App\Models\Server;
use App\Models\Tag;
use App\Support\DisplaySettings;
use App\Support\PackageHistory;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV export of the package history (package_changes): which servers, which period, which columns. */
class PackageHistoryExport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowDownTray;

    protected static ?string $navigationLabel = 'Export historique';

    protected static ?string $title = 'Export de l’historique des paquets';

    protected static ?string $slug = 'export-historique';

    protected static ?int $navigationSort = 5;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'changes' => array_keys(PackageChange::CHANGES),
            'columns' => array_keys(PackageHistory::COLUMNS),
            'from' => now()->setTimezone(DisplaySettings::timezone())->subMonth()->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Serveurs')
                    ->description('Sans choix, tous les serveurs. Avec des serveurs et des tags, ceux qui répondent aux deux.')
                    ->columns(2)
                    ->schema([
                        Select::make('servers')
                            ->label('Serveurs')
                            ->multiple()
                            ->searchable()
                            ->options(fn () => Server::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder('Tous les serveurs'),
                        Select::make('tags')
                            ->label('Tags')
                            ->multiple()
                            ->options(fn () => Tag::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder('Tous les tags')
                            ->visible(fn () => Tag::query()->exists()),
                    ]),
                Section::make('Changements')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('from')->label('Du')->native(false)->displayFormat(DisplaySettings::dateFormat()),
                        DatePicker::make('to')->label('Au (inclus)')->native(false)->displayFormat(DisplaySettings::dateFormat())
                            ->afterOrEqual('from'),
                        CheckboxList::make('changes')
                            ->label('Types')
                            ->options(array_map(fn (array $change) => ucfirst($change['label']), PackageChange::CHANGES))
                            ->columns(2)
                            ->required()
                            ->validationMessages(['required' => 'Choisissez au moins un type de changement.']),
                        Grid::make(1)->schema([
                            Select::make('components')
                                ->label('Éléments')
                                ->multiple()
                                ->options(array_map(fn (array $component) => $component['label'], PackageHistory::COMPONENTS))
                                ->placeholder('Tous les paquets')
                                ->helperText('Apache, PHP, MySQL… : seulement les paquets de ces éléments.'),
                            TextInput::make('package')->label('Paquet contient')->placeholder('openssl, php8.3…')->maxLength(255),
                            Toggle::make('security_only')->label('Mises à jour de sécurité seulement'),
                        ]),
                    ]),
                Section::make('Colonnes')
                    ->description('Dates dans le fuseau '.DisplaySettings::timezone().', au format AAAA-MM-JJ HH:MM. '
                        .'Fichier CSV (UTF-8, séparateur « ; ») qui s’ouvre directement dans Excel ou LibreOffice.')
                    ->schema([
                        CheckboxList::make('columns')
                            ->hiddenLabel()
                            ->options(PackageHistory::COLUMNS)
                            ->columns(3)
                            ->bulkToggleable()
                            ->required()
                            ->validationMessages(['required' => 'Choisissez au moins une colonne.']),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('export')
                ->footer([
                    Actions::make([
                        Action::make('export')->label('Exporter en CSV')->icon('heroicon-o-arrow-down-tray')->submit('export'),
                    ]),
                ]),
        ]);
    }

    public function export(): StreamedResponse
    {
        $filters = $this->form->getState();
        $name = 'historique-paquets-'.now()->setTimezone(DisplaySettings::timezone())->format('Y-m-d-His').'.csv';

        return response()->streamDownload(
            fn () => print (PackageHistory::csv($filters)),
            $name,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
