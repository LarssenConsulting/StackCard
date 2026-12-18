<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One package installed, upgraded, downgraded or removed on a server, found by comparing two packages
 * sections (App\Support\PackageHistory). Never edited by hand; kept when the section states are pruned.
 */
class PackageChange extends Model
{
    public $timestamps = false;

    public const CHANGES = [
        'upgraded' => ['label' => 'mis à jour', 'color' => 'success'],
        'installed' => ['label' => 'installé', 'color' => 'info'],
        'downgraded' => ['label' => 'rétrogradé', 'color' => 'warning'],
        'removed' => ['label' => 'supprimé', 'color' => 'gray'],
    ];

    protected $fillable = [
        'server_id', 'server_section_id', 'package', 'arch', 'change', 'from_version', 'to_version', 'security',
        'installed_at', 'detected_at',
    ];

    protected function casts(): array
    {
        return ['security' => 'boolean', 'installed_at' => 'datetime', 'detected_at' => 'datetime'];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** « mis à jour », « installé »… */
    public static function label(string $change): string
    {
        return self::CHANGES[$change]['label'] ?? $change;
    }
}
