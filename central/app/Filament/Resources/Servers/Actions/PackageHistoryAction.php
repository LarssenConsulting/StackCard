<?php

namespace App\Filament\Resources\Servers\Actions;

use App\Models\Server;
use App\Support\PackageHistory;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;

/**
 * « Historique »: the packages installed, upgraded or removed on a server, in a modal; every package, or
 * those of one component (PackageHistory::COMPONENTS) from its line on the sheet or its column in the list.
 */
class PackageHistoryAction
{
    public static function make(?string $component = null): Action
    {
        $label = $component === null ? null : PackageHistory::COMPONENTS[$component]['label'];

        return Action::make($component === null ? 'packageHistory' : "history_{$component}")
            ->label('Historique')
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->tooltip($label === null ? null : "Historique {$label}")
            ->modalHeading(fn (Server $record) => $label === null
                ? "Historique des paquets de {$record->name}"
                : "Historique {$label} de {$record->name}")
            ->modalDescription(($label === null
                ? 'Changements constatés entre deux inventaires (paquets installés, mis à jour, rétrogradés, supprimés).'
                : 'Paquets concernés : '.implode(', ', str_replace('%', '*', PackageHistory::COMPONENTS[$component]['packages'])).'.')
                .' L’export de plusieurs serveurs se fait depuis « Export historique ».')
            ->modalContent(fn (Server $record) => view('filament.package-history-modal', ['server' => $record, 'component' => $component]))
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fermer');
    }
}
