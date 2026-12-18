<?php

namespace App\Filament\Resources\Servers\Actions;

use App\Models\Server;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;

/** « Historique »: the packages installed, upgraded or removed on a server, in a modal. */
class PackageHistoryAction
{
    public static function make(): Action
    {
        return Action::make('packageHistory')
            ->label('Historique')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->modalHeading(fn (Server $record) => "Historique des paquets de {$record->name}")
            ->modalDescription('Changements constatés entre deux inventaires (paquets installés, mis à jour, rétrogradés, supprimés). '
                .'L’export de plusieurs serveurs se fait depuis « Export historique ».')
            ->modalContent(fn (Server $record) => view('filament.package-history-modal', ['server' => $record]))
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fermer');
    }
}
