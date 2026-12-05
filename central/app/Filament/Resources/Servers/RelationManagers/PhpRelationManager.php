<?php

namespace App\Filament\Resources\Servers\RelationManagers;

use App\Models\ServerPhpVersion;
use App\Support\DisplaySettings;
use App\Support\PhpVersions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * « PHP » tab: one row per installed branch (server_php_versions), with its SAPIs, the exact and package
 * versions, where the package comes from and when its fixes stop (App\Support\PhpVersions).
 */
class PhpRelationManager extends RelationManager
{
    protected static string $relationship = 'phpVersions';

    protected static ?string $title = 'PHP';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('Un paquet des dépôts Ubuntu reste corrigé par Canonical jusqu’à la fin de sa version d’Ubuntu '
                .'(ou de l’ESM avec Ubuntu Pro) ; tout autre paquet (PPA, autre dépôt) suit les dates de php.net. '
                .'« Fin proche » : moins de '.PhpVersions::warningMonths().' mois.')
            ->defaultSort('id')
            ->paginated(false)
            ->emptyStateHeading('Aucune version de PHP connue')
            ->emptyStateDescription('Aucun paquet PHP installé, ou pas encore d’inventaire avec la section packages (agent 0.5 ou plus récent).')
            ->emptyStateIcon('heroicon-o-code-bracket')
            ->columns([
                TextColumn::make('branch')
                    ->label('Branche')
                    ->badge()
                    ->color(fn (ServerPhpVersion $record) => PhpVersions::STATUSES[$record->supportStatus()]['color']),
                TextColumn::make('php_version')
                    ->label('Version')
                    ->fontFamily('mono')
                    ->placeholder('—')
                    ->description(fn (ServerPhpVersion $record) => $record->package_version ? 'paquet '.$record->package_version : null),
                TextColumn::make('sapis')
                    ->label('Types')
                    ->badge()
                    ->state(fn (ServerPhpVersion $record) => array_map(self::sapiLabel(...), $record->sapis ?? []))
                    ->color(fn (string $state) => match (true) {
                        str_ends_with($state, '(inactif)') => 'gray',
                        str_ends_with($state, '(actif)') => 'success',
                        default => 'info',
                    })
                    ->placeholder('—'),
                TextColumn::make('origin')
                    ->label('Provenance')
                    ->formatStateUsing(fn (string $state) => PhpVersions::ORIGINS[$state] ?? $state)
                    ->description(fn (ServerPhpVersion $record) => $record->origin_detail)
                    ->wrap(),
                TextColumn::make('supported_until')
                    ->label('Support')
                    ->badge()
                    ->state(fn (ServerPhpVersion $record) => PhpVersions::STATUSES[$record->supportStatus()]['label'])
                    ->color(fn (ServerPhpVersion $record) => PhpVersions::STATUSES[$record->supportStatus()]['color'])
                    ->description(fn (ServerPhpVersion $record) => self::supportText($record)),
            ]);
    }

    /** « fpm (actif) », « apache2 (inactif) », or the name alone when the agent cannot tell (cgi, phpdbg, embed). */
    public static function sapiLabel(array $sapi): string
    {
        $name = (string) ($sapi['sapi'] ?? '?');

        return match ($sapi['active'] ?? null) {
            true => "{$name} (actif)",
            false => "{$name} (inactif)",
            default => $name,
        };
    }

    public static function supportText(ServerPhpVersion $record): string
    {
        $basis = PhpVersions::BASES[$record->support_basis] ?? $record->support_basis;
        if ($record->supported_until === null) {
            return $record->support_basis === 'php'
                ? 'branche absente du calendrier de php.net connu de StackCard'
                : 'version d’Ubuntu inconnue de StackCard';
        }
        $date = $record->supported_until->format(DisplaySettings::dateFormat());

        return $record->supportStatus() === 'eol' ? "terminé le {$date} ({$basis})" : "jusqu’au {$date} ({$basis})";
    }
}
