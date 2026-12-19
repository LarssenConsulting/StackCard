<?php

namespace App\Models;

use App\Support\DisplaySettings;
use App\Support\DockerImageReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Docker container of a server, running or not, with the host ports it publishes. */
class DockerContainer extends Model
{
    public const STATES = [
        'running' => 'En marche',
        'restarting' => 'Redémarre',
        'paused' => 'En pause',
        'created' => 'Créé',
        'exited' => 'Arrêté',
        'dead' => 'Mort',
    ];

    protected $fillable = [
        'server_id', 'container_id', 'name', 'image', 'image_reference', 'image_digest', 'image_pulled_digest',
        'image_version', 'state', 'ports',
        'compose_project', 'compose_service', 'compose_dir', 'restart_policy', 'started_at',
    ];

    protected function casts(): array
    {
        return [
            'ports' => 'array',
            'started_at' => 'datetime',
        ];
    }

    public function ports(): array
    {
        return array_values(array_unique(array_column($this->ports, 'port')));
    }

    /** Published on an address other machines can reach, not only behind a local reverse proxy. */
    public function isExposed(): bool
    {
        return collect($this->ports)->contains(fn (array $port) => ! in_array($port['address'], NodeApp::LOOPBACK, true));
    }

    /** "project / service" for a Compose container, else its name. */
    public function label(): string
    {
        return $this->compose_project && $this->compose_service
            ? "{$this->compose_project} / {$this->compose_service}"
            : $this->name;
    }

    public function stateLabel(): string
    {
        return self::STATES[$this->state] ?? (string) $this->state;
    }

    /** Whether the image the container runs is still the one its tag names on the registry. */
    public const IMAGE_STATUSES = [
        'up_to_date' => ['label' => 'À jour', 'color' => 'success'],
        'outdated' => ['label' => 'Obsolète', 'color' => 'warning'],
        'recreate' => ['label' => 'À recréer', 'color' => 'warning'],
        'unknown' => ['label' => 'Inconnue', 'color' => 'gray'],
    ];

    /** The registry's answer for this container's tag (DockerImageCheck). */
    public function imageCheck(): BelongsTo
    {
        return $this->belongsTo(DockerImageCheck::class, 'image_reference', 'reference');
    }

    /** Containers whose image is no longer the one their tag names on the registry (outdated or to recreate). */
    public function scopeImageBehind(Builder $query): Builder
    {
        return $query->whereNotNull('image_digest')->whereHas('imageCheck', fn (Builder $q) => $q
            ->whereNotNull('remote_digest')->whereColumn('docker_image_checks.remote_digest', '!=', 'docker_containers.image_digest'));
    }

    /**
     * `up_to_date`, `outdated` (the registry has a newer image for the tag), `recreate` (it was pulled, the
     * container still runs the old one) or `unknown`, with the reason in `detail`.
     *
     * @return array{status: string, label: string, color: string, detail: string}
     */
    public function imageStatus(): array
    {
        $image = DockerImageReference::parse($this->image_reference);
        $check = $this->imageCheck;
        $checkedAt = $check?->checked_at ? ' (vérifiée le '.DisplaySettings::formatDateTime($check->checked_at, ' à ').')' : '';
        $error = $check?->error ? " · dernière vérification en erreur : {$check->error}" : '';

        [$status, $detail] = match (true) {
            $image === null => ['unknown', str_contains((string) $this->image, '@')
                ? 'Image épinglée par empreinte : pas de tag à comparer.'
                : 'Référence d’image non reconnue.'],
            $this->image_digest === null => ['unknown', 'Pas d’empreinte de registre : image construite sur le serveur, ou agent antérieur à 0.5.'],
            ! $image->isCheckable() => ['unknown', "Registre {$image->registry} non interrogé : seuls les registres publics connus le sont."],
            $check?->remote_digest === null => ['unknown', 'Pas encore vérifiée auprès du registre.'.$error],
            $check->remote_digest === $this->image_digest => ['up_to_date', "Dernière image du tag {$image->tag}{$checkedAt}.{$error}"],
            $check->remote_digest === $this->image_pulled_digest => ['recreate',
                "La nouvelle image du tag {$image->tag} est téléchargée, mais le conteneur tourne encore sur l’ancienne "
                ."(à recréer, par exemple docker compose up -d){$checkedAt}.{$error}"],
            default => ['outdated', "Une image plus récente existe pour le tag {$image->tag} sur le registre{$checkedAt}.{$error}"],
        };

        return ['status' => $status, ...self::IMAGE_STATUSES[$status], 'detail' => $detail];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }
}
