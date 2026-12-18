@livewire(\App\Livewire\PackageHistoryTable::class, ['serverId' => $server->id, 'component' => $component ?? null], key('package-history-'.$server->id.'-'.($component ?? 'all')))
