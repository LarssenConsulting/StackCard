<?php

namespace App\Actions;

use App\Models\PackageChange;
use App\Models\ServerSection;
use App\Support\PackageHistory;

/**
 * Record what changed in dpkg when a new state of a server's packages section arrives, against the
 * previous valid one. The first state of a server is the baseline: nothing is recorded. A state already
 * recorded is skipped, so the backfill command can run any number of times.
 */
class RecordPackageChanges
{
    public function __invoke(ServerSection $section): int
    {
        if ($section->section !== 'packages' || $section->error !== null || ! is_array($section->data)
            || PackageChange::query()->where('server_section_id', $section->id)->exists()) {
            return 0;
        }
        $previous = $this->before($section, 'packages');
        if ($previous === null || ! is_array($previous->data)) {
            return 0;
        }
        // The APT report known before this state: what was pending, and whether it was a security fix.
        $upgrades = $this->before($section, 'apt_updates')?->data['upgrades'] ?? null;

        $rows = PackageHistory::diff($previous->data, $section->data, is_array($upgrades) ? $upgrades : null);
        $detectedAt = $section->first_seen_at ?? now();
        foreach (array_chunk($rows, 500) as $chunk) {
            PackageChange::insert(array_map(fn (array $row) => $row + [
                'server_id' => $section->server_id,
                'server_section_id' => $section->id,
                'detected_at' => $detectedAt,
            ], $chunk));
        }

        return count($rows);
    }

    private function before(ServerSection $section, string $name): ?ServerSection
    {
        return ServerSection::query()
            ->where('server_id', $section->server_id)->where('section', $name)->where('id', '<', $section->id)
            ->whereNull('error')->whereNotNull('data')->orderByDesc('id')->first();
    }
}
