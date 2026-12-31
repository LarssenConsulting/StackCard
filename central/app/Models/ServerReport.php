<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A PDF report of a server for one audience (client or RSSI), stored on the private disk. Admins only. */
class ServerReport extends Model
{
    public const AUDIENCES = [
        'client' => ['label' => 'Rapport client', 'short' => 'Client', 'color' => 'info'],
        'rssi' => ['label' => 'Rapport RSSI', 'short' => 'RSSI', 'color' => 'warning'],
    ];

    protected $fillable = ['server_id', 'user_id', 'audience', 'period_from', 'period_to', 'path', 'size'];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (ServerReport $report) => Storage::disk('local')->delete($report->path));
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** rapport-rssi-web01-2026-12-30.pdf */
    public function downloadName(): string
    {
        return "rapport-{$this->audience}-{$this->server->slug}-{$this->created_at->format('Y-m-d')}.pdf";
    }
}
