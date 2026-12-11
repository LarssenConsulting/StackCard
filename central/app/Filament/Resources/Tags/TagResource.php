<?php

namespace App\Filament\Resources\Tags;

use App\Filament\Resources\Tags\Pages\CreateTag;
use App\Filament\Resources\Tags\Pages\EditTag;
use App\Filament\Resources\Tags\Pages\ListTags;
use App\Models\Tag;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Server tags, each one an Ansible group `tag_<slug>` (admins only, TagPolicy). */
class TagResource extends Resource
{
    protected static ?string $model = Tag::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $modelLabel = 'tag';

    protected static ?string $pluralModelLabel = 'tags';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|UnitEnum|null $navigationGroup = 'Réglages';

    protected static ?int $navigationSort = 80;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Libellé')
                ->required()
                ->maxLength(Tag::NAME_MAX)
                ->unique(ignoreRecord: true)
                ->validationMessages(['unique' => 'Ce libellé est déjà pris.'])
                ->live(onBlur: true)
                // The slug follows the label until someone edits it by hand, and only before creation.
                ->afterStateUpdated(function (Get $get, Set $set, ?string $state, ?string $old, string $operation) {
                    if ($operation !== 'create') {
                        return;
                    }
                    $current = (string) $get('slug');
                    if ($current === '' || $current === Tag::slugFrom((string) $old)) {
                        $set('slug', Tag::slugFrom((string) $state));
                    }
                }),
            TextInput::make('slug')
                ->label('Identifiant')
                ->prefix(Tag::GROUP_PREFIX)
                ->helperText('Nom du groupe Ansible : tag_<identifiant>. Lettres minuscules, chiffres et « _ ». Figé après la création.')
                ->required()
                ->maxLength(Tag::SLUG_MAX)
                ->regex('/'.Tag::SLUG_PATTERN.'/')
                ->unique(ignoreRecord: true)
                ->validationMessages(['unique' => 'Cet identifiant est déjà pris.', 'regex' => 'Lettres minuscules, chiffres et « _ » entre deux mots seulement.'])
                // Disabled fields are not saved: the slug of an existing tag can never change.
                ->disabled(fn (string $operation) => $operation !== 'create'),
            Select::make('color')
                ->label('Couleur')
                ->options(Tag::COLORS)
                ->placeholder('Gris'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->emptyStateHeading('Aucun tag')
            ->emptyStateDescription('Un tag regroupe des serveurs : il devient le groupe Ansible tag_<identifiant> dans Semaphore.')
            ->columns([
                TextColumn::make('name')
                    ->label('Libellé')
                    ->badge()
                    ->color(fn (Tag $record) => $record->color ?? 'gray')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Groupe Ansible')
                    ->formatStateUsing(fn (Tag $record) => $record->groupName())
                    ->copyable()
                    ->fontFamily('mono')
                    ->searchable(),
                TextColumn::make('servers_count')
                    ->label('Serveurs')
                    ->counts('servers')
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                self::deleteAction(),
            ]);
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (Tag $record) => "Le groupe Ansible {$record->groupName()} disparaîtra de l’inventaire : les playbooks qui le ciblent ne trouveront plus ces serveurs.");
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTags::route('/'),
            'create' => CreateTag::route('/create'),
            'edit' => EditTag::route('/{record}/edit'),
        ];
    }
}
