<?php

namespace App\Models;

use App\Support\DisplaySettings;
use App\Support\DockerImageReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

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
        'server_id', 'container_id', 'name', 'image', 'image_reference', 'image_digest', 'image_pulled_digest', 'image_created_at',
        'image_version', 'state', 'ports',
        'compose_project', 'compose_service', 'compose_dir', 'restart_policy', 'started_at',
    ];

    protected function casts(): array
    {
        return [
            'ports' => 'array',
            'started_at' => 'datetime',
            'image_created_at' => 'datetime',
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
     * @return array{status: string, label: string, color: string, short: ?string, detail: string}
     */
    public function imageStatus(): array
    {
        $image = DockerImageReference::parse($this->image_reference);
        $check = $this->imageCheck;
        $checkedAt = $check?->checked_at ? ' (vérifiée le '.DisplaySettings::formatDateTime($check->checked_at, ' à ').')' : '';
        $error = $check?->error ? " · dernière vérification en erreur : {$check->error}" : '';

        [$status, $short, $detail] = match (true) {
            $image === null && str_contains((string) $this->image, '@') => ['unknown', 'épinglée par empreinte',
                'Image épinglée par empreinte : pas de tag à comparer.'],
            // Stored before the central knew how to read it: the next inventory fills it in.
            $image === null && DockerImageReference::parse($this->image) !== null => ['unknown', 'en attente du prochain inventaire',
                'Le central n’a pas encore reçu d’inventaire de ce serveur depuis sa mise à jour (au plus une heure ; sudo discover-agent run pour l’envoyer tout de suite).'],
            $image === null => ['unknown', 'référence non reconnue', 'Référence d’image non reconnue.'],
            $this->image_digest === null => ['unknown', 'image sans empreinte de registre',
                'Pas d’empreinte de registre : image construite sur le serveur, ou agent antérieur à 0.5.'],
            ! $image->isCheckable() => ['unknown', 'registre non interrogé',
                "Registre {$image->registry} non interrogé : seuls les registres publics connus le sont."],
            $check?->remote_digest === null => ['unknown', $check?->error ? 'vérification en erreur' : 'pas encore vérifiée',
                'Pas encore vérifiée auprès du registre (toutes les heures).'.$error],
            $check->remote_digest === $this->image_digest => ['up_to_date', null, "Dernière image du tag {$image->tag}{$checkedAt}.{$error}"],
            $check->remote_digest === $this->image_pulled_digest => ['recreate', 'nouvelle image téléchargée',
                "La nouvelle image du tag {$image->tag} est téléchargée, mais le conteneur tourne encore sur l’ancienne "
                ."(à recréer, par exemple docker compose up -d){$checkedAt}.{$error}"],
            default => ['outdated', "nouvelle image pour {$image->tag}",
                "Une image plus récente existe pour le tag {$image->tag} sur le registre{$checkedAt}.{$error}"],
        };

        return ['status' => $status, ...self::IMAGE_STATUSES[$status], 'short' => $short, 'detail' => $detail];
    }

    /** sha256:1a2b3c4d: enough to tell two images apart at a glance. */
    public static function shortDigest(?string $digest): ?string
    {
        return $digest === null ? null : substr($digest, 0, 15);
    }

    /** « Image du 06/12/2026 », in the display timezone and date format. */
    public static function imageDate(?\DateTimeInterface $date): ?string
    {
        return $date === null ? null
            : 'Image du '.Carbon::instance($date)->setTimezone(DisplaySettings::timezone())->format(DisplaySettings::dateFormat());
    }

    /**
     * The « Disponible » cell: « À jour », else the newer image by its version (its date below), by its date when it
     * has no version label, or by the start of its digest. The colour tells outdated; only « À recréer » is said.
     *
     * @return array{label: string, description: ?string}
     */
    public function availableImage(): array
    {
        $status = $this->imageStatus();
        if (! in_array($status['status'], ['outdated', 'recreate'], true)) {
            return ['label' => $status['label'], 'description' => $status['short']];
        }
        $check = $this->imageCheck;
        $known = $check->details_digest === $check->remote_digest;
        $version = $known ? $check->remote_version : null;
        $date = $known ? self::imageDate($check->remote_created_at) : null;
        $recreate = $status['status'] === 'recreate' ? 'déjà téléchargée, conteneur à recréer' : null;

        return [
            'label' => $version ?? $date ?? self::shortDigest($check->remote_digest),
            'description' => implode(' · ', array_filter([$version !== null ? $date : null, $recreate])) ?: null,
        ];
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
