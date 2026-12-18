<?php

namespace App\Console\Commands;

use App\Actions\RecordPackageChanges;
use App\Models\ServerSection;
use Illuminate\Console\Command;

class BackfillPackageChanges extends Command
{
    protected $signature = 'discover:backfill-package-changes';

    protected $description = 'Reconstruit l’historique des paquets depuis les états de la section packages encore conservés (sans doublon)';

    public function handle(RecordPackageChanges $record): int
    {
        $total = 0;
        ServerSection::query()->where('section', 'packages')->whereNull('error')->whereNotNull('data')
            ->select('id')->orderBy('id')
            ->chunkById(20, function ($ids) use ($record, &$total) {
                // One state at a time: each one can weigh megabytes.
                foreach ($ids as $id) {
                    $total += $record(ServerSection::findOrFail($id->id));
                }
            });
        $this->info("{$total} changement(s) de paquet enregistré(s).");

        return self::SUCCESS;
    }
}
