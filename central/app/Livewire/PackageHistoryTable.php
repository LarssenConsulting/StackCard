<?php

namespace App\Livewire;

use App\Models\PackageChange;
use App\Support\DisplaySettings;
use App\Support\PackageHistory;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The package history of one server (package_changes), shown in the « Historique » modal. */
class PackageHistoryTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    #[Locked]
    public int $serverId;

    /** A key of PackageHistory::COMPONENTS, or null for every package. */
    #[Locked]
    public ?string $component = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(PackageHistory::forComponents(
                PackageChange::query()->where('server_id', $this->serverId),
                $this->component === null ? [] : [$this->component],
            ))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('detected_at')->orderBy('package')->orderBy('id'))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading(fn () => $this->component === null ? 'Aucun changement de paquet enregistré'
                : 'Aucun changement enregistré pour '.PackageHistory::COMPONENTS[$this->component]['label'])
            ->emptyStateDescription('L’historique commence au deuxième inventaire contenant la liste des paquets (agent 0.5 ou plus récent).')
            ->emptyStateIcon('heroicon-o-clock')
            ->columns([
                TextColumn::make('detected_at')
                    ->label('Détecté le')
                    ->dateTime()
                    ->sortable()
                    ->description(fn (PackageChange $record) => $record->installed_at === null ? null
                        : 'installé le '.DisplaySettings::formatDateTime($record->installed_at, ' à ')),
                TextColumn::make('package')
                    ->label('Paquet')
                    ->searchable()
                    ->sortable()
                    ->fontFamily('mono')
                    ->description(fn (PackageChange $record) => $record->arch),
                TextColumn::make('change')
                    ->label('Changement')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => PackageChange::label($state))
                    ->color(fn (string $state) => PackageChange::CHANGES[$state]['color'] ?? 'gray'),
                TextColumn::make('from_version')->label('Avant')->fontFamily('mono')->placeholder('—'),
                TextColumn::make('to_version')->label('Après')->fontFamily('mono')->placeholder('—'),
                TextColumn::make('security')
                    ->label('Sécurité')
                    ->badge()
                    ->state(fn (PackageChange $record) => match ($record->security) {
                        true => 'sécurité',
                        false => 'non',
                        null => null,
                    })
                    ->color(fn (?string $state) => $state === 'sécurité' ? 'danger' : 'gray')
                    ->tooltip('Selon le dernier rapport APT reçu avant la mise à jour ; vide quand il ne l’annonçait pas')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('change')
                    ->label('Changement')
                    ->multiple()
                    ->options(array_map(fn (array $change) => $change['label'], PackageChange::CHANGES)),
                Filter::make('security')
                    ->label('Mises à jour de sécurité')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('security', true)),
            ]);
    }

    public function render(): View
    {
        return view('livewire.package-history-table');
    }
}
