<?php

namespace App\Models;

use App\Support\PhpVersions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One installed PHP branch of a server, with its SAPIs, provenance and end of support (App\Support\PhpVersions).
 * Rebuilt at each inventory; never edited by hand.
 */
class ServerPhpVersion extends Model
{
    protected $fillable = [
        'server_id', 'branch', 'php_version', 'package_version', 'sapis', 'origin', 'origin_detail',
        'support_basis', 'supported_until',
    ];

    protected function casts(): array
    {
        return ['sapis' => 'array', 'supported_until' => 'date'];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** `eol`, `ending`, `supported` or `unknown`, as of today. */
    public function supportStatus(): string
    {
        return PhpVersions::status($this->supported_until);
    }

    /** The package version (it tells whether the distribution's patches are in), else the exact one, else the branch. */
    public function displayVersion(): string
    {
        return $this->package_version ?: ($this->php_version ?: $this->branch);
    }

    /** The fields the read API returns, one by one. */
    public function toApi(): array
    {
        return [
            'branch' => $this->branch,
            'php_version' => $this->php_version,
            'package_version' => $this->package_version,
            'sapis' => $this->sapis ?? [],
            'origin' => $this->origin,
            'origin_detail' => $this->origin_detail,
            'support_basis' => $this->support_basis,
            'supported_until' => $this->supported_until?->toDateString(),
            'support_status' => $this->supportStatus(),
        ];
    }
}
