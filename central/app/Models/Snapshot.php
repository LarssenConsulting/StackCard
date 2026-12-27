<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Snapshot extends Model
{
    /** A quarter of history: older snapshots and section states go (discover:prune-snapshots, every night). */
    public const RETENTION_DAYS = 90;

    protected $fillable = [
        'server_id', 'received_at', 'source_ip', 'schema_version', 'payload', 'error_count', 'warnings',
    ];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'payload' => 'array', 'warnings' => 'array'];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
