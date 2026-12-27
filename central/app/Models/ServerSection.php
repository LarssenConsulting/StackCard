<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One state of one detailed section (packages, kernel, ...) of a server. A new row is added only
 * when the state changes; an unchanged state just moves last_seen_at forward.
 */
class ServerSection extends Model
{
    /** Same names and order as SECTION_NAMES in the agent (agent/discover_agent/sections/core.py). */
    public const NAMES = [
        'packages', 'apt_sources', 'apt_updates', 'kernel', 'restart_needed', 'mounts', 'kernel_surface', 'network',
        'ssh', 'php', 'apache', 'site_dependencies', 'node_apps', 'docker', 'persistence', 'integrity', 'code_patterns',
    ];

    /** Largest `data` kept for one section, as JSON (the agent applies the same cap). */
    public const MAX_BYTES = 4194304;

    protected $fillable = [
        'server_id', 'section', 'collected_at', 'sha256', 'error', 'source_errors', 'data',
        'first_seen_at', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime',
            'source_errors' => 'array', 'data' => 'array',
        ];
    }

    /**
     * `data` as one reader may see it: the whole Apache config files (`apache` section, agent 0.11) only when
     * $fileContents, that is for an admin in the panel; the read API and other accounts get path, order, size and
     * `too_large` alone. The masking on the server is best effort: a value it misses must not reach everyone.
     */
    public function dataFor(bool $fileContents): mixed
    {
        $data = $this->data;
        if ($fileContents || $this->section !== 'apache' || ! is_array($data['files'] ?? null)) {
            return $data;
        }
        $data['files'] = array_map(fn ($file) => is_array($file) ? array_diff_key($file, ['content' => true]) : $file, $data['files']);

        return $data;
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
