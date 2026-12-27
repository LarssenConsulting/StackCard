<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One AI review of a server's Apache configuration: its state, findings and proposed replacement files. */
class ApacheConfigReview extends Model
{
    public const STATUSES = [
        'pending' => ['label' => 'En attente', 'color' => 'gray'],
        'running' => ['label' => 'En cours', 'color' => 'info'],
        'done' => ['label' => 'Terminée', 'color' => 'success'],
        'failed' => ['label' => 'Échec', 'color' => 'danger'],
    ];

    public const SEVERITIES = [
        'critical' => ['label' => 'critique', 'color' => 'danger'],
        'high' => ['label' => 'élevée', 'color' => 'danger'],
        'medium' => ['label' => 'moyenne', 'color' => 'warning'],
        'low' => ['label' => 'faible', 'color' => 'info'],
        'info' => ['label' => 'info', 'color' => 'gray'],
    ];

    /** A review still pending or running after this long is taken as lost (worker killed): a new one may start. */
    public const STALE_AFTER_MINUTES = 30;

    protected $fillable = [
        'server_id', 'user_id', 'status', 'driver', 'model', 'input_sha256', 'summary', 'findings', 'proposed_files',
        'usage', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'findings' => 'array', 'proposed_files' => 'array', 'usage' => 'array',
            'started_at' => 'datetime', 'finished_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Pending or running, and recent enough to still be alive. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'running'])->where('created_at', '>', now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    /** « 1 critique · 2 moyenne » from the findings, most severe first. */
    public function findingsSummary(): ?string
    {
        if ($this->status !== 'done') {
            return null;
        }
        $counts = collect($this->findings ?? [])->countBy('severity');

        return $counts->isEmpty() ? 'aucun constat' : collect(self::SEVERITIES)
            ->filter(fn ($s, $key) => $counts->has($key))
            ->map(fn ($s, $key) => $counts[$key].' '.$s['label'])
            ->implode(' · ');
    }
}
