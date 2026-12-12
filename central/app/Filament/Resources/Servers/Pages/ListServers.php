<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Concerns\RemembersRecordsPerPage;
use App\Filament\Resources\Servers\ServerResource;
use App\Filament\Resources\Servers\Actions\LockSlugsAction;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use App\Models\Server;
use Illuminate\Support\Facades\DB;

class ListServers extends ListRecords
{
    use RemembersRecordsPerPage;

    protected static string $resource = ServerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LockSlugsAction::make(),
            CreateAction::make(),
        ];
    }

    /**
     * Filament numbers the dragged records 1..k, which breaks the shared order as soon as a filter or a
     * search hides some servers. Here the shown servers swap among the places they already held, and the
     * whole list is renumbered 1..n, so the hidden ones keep their place.
     *
     * @param  array<int | string>  $order
     */
    public function reorderTable(array $order, int | string | null $draggedRecordKey = null): void
    {
        if (! $this->getTable()->isReorderable()) {
            return;
        }

        $this->getTable()->callBeforeReordering($order);
        $moved = array_map('intval', array_values($order));
        DB::transaction(function () use ($moved): void {
            $all = Server::query()->orderBy('sort_order')->orderBy('id')->lockForUpdate()->pluck('id')->all();
            $shown = array_values(array_intersect($all, $moved));
            if (count($shown) !== count($moved) || count(array_unique($moved)) !== count($moved)) {
                return; // an unknown or duplicated id: leave the order alone
            }
            $next = $moved;
            foreach ($all as $index => $id) {
                if (in_array($id, $shown, true)) {
                    $all[$index] = array_shift($next);
                }
            }
            foreach ($all as $position => $id) {
                Server::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });
        $this->getTable()->callAfterReordering($order);
        // As Filament does: the « monter / descendre » buttons render from these cached records.
        $this->flushCachedTableRecords();
    }
}
