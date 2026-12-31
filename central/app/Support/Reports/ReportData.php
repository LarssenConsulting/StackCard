<?php

namespace App\Support\Reports;

use App\Models\DockerContainer;
use App\Models\PackageChange;
use App\Models\Server;
use App\Support\CompanySettings;
use App\Support\DisplaySettings;
use App\Support\FirewallStatus;
use App\Support\PhpVersions;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Everything a server report shows, computed once for both audiences: identity, the green / orange / red state of
 * each point (no AI: rules on the data, see docs/superpowers/specs/2026-12-30-server-reports-design.md), and the
 * detail of each part. Every string is escaped by the Blade views.
 */
final class ReportData
{
    public const LEVELS = [
        'ok' => ['label' => 'Bon état', 'color' => '#15803d'],
        'warning' => ['label' => 'À surveiller', 'color' => '#c2410c'],
        'danger' => ['label' => 'Action requise', 'color' => '#b91c1c'],
    ];

    private const SILENT_AFTER_HOURS = 3;

    /** @return array<string, mixed> */
    public static function for(Server $server, CarbonInterface $from, CarbonInterface $to): array
    {
        $server->loadMissing(['client', 'sites', 'phpVersions', 'updates', 'dockerContainers.imageCheck', 'nodeApps']);
        $date = fn (?CarbonInterface $d) => $d?->copy()->setTimezone(DisplaySettings::timezone())->format(DisplaySettings::dateFormat());
        $checks = self::checks($server);
        $levels = array_column($checks, 'level');
        $changes = $server->packageChanges()
            ->whereBetween('detected_at', [Carbon::parse($from->toDateString(), DisplaySettings::timezone())->startOfDay()->utc(),
                Carbon::parse($to->toDateString(), DisplaySettings::timezone())->endOfDay()->utc()])
            ->orderBy('detected_at')->orderBy('package')->get();
        $review = $server->apacheConfigReviews()->where('status', 'done')->latest('id')->first();

        return [
            'company' => ['name' => CompanySettings::name(), 'details' => CompanySettings::details(), 'logo' => self::image(CompanySettings::logoPath())],
            'client' => $server->client ? [
                'name' => $server->client->name, 'logo' => self::image($server->client->logo_path),
                'rssi_name' => $server->client->rssi_name, 'rssi_email' => $server->client->rssi_email,
            ] : null,
            'server' => [
                'name' => $server->name, 'slug' => $server->slug, 'host' => $server->fqdn ?: $server->hostname,
                'address' => $server->effectiveAddress(), 'os' => $server->os, 'kernel' => $server->kernel,
                'virtualization' => $server->virtualization, 'agent' => $server->agent_version,
                'last_seen' => $server->last_seen_at ? DisplaySettings::formatDateTime($server->last_seen_at, ' à ') : null,
                'reboot_required' => (bool) $server->reboot_required, 'apache' => $server->apache_package_version ?: $server->apache_version,
            ],
            'period' => ['from' => $date($from), 'to' => $date($to)],
            'generated_at' => DisplaySettings::formatDateTime(now(), ' à '),
            'checks' => $checks,
            'overall' => in_array('danger', $levels, true) ? 'danger' : (in_array('warning', $levels, true) ? 'warning' : 'ok'),
            'levels' => self::LEVELS,
            'sites' => self::sites($server, $date),
            'updates_state' => $server->updatesState(),
            'updates' => $server->updates->sortBy([['security', 'desc'], ['package', 'asc']])->map(fn ($u) => [
                'package' => $u->package, 'installed' => $u->installed_version, 'candidate' => $u->candidate_version, 'security' => (bool) $u->security,
            ])->values()->all(),
            'changes' => $changes->map(fn (PackageChange $c) => [
                'date' => $date($c->detected_at), 'package' => $c->package, 'change' => PackageChange::label($c->change),
                'from' => $c->from_version, 'to' => $c->to_version, 'security' => $c->security,
            ])->all(),
            'changes_summary' => [
                'upgraded' => $changes->where('change', 'upgraded')->count(),
                'security' => $changes->where('security', true)->count(),
                'installed' => $changes->where('change', 'installed')->count(),
                'removed' => $changes->where('change', 'removed')->count(),
            ],
            'php' => $server->phpVersions->sortBy('id')->map(fn ($php) => [
                'branch' => $php->branch, 'version' => $php->php_version, 'package' => $php->package_version,
                'origin' => PhpVersions::ORIGINS[$php->origin] ?? $php->origin,
                'until' => $date($php->supported_until),
                'status' => PhpVersions::STATUSES[$php->supportStatus()]['label'],
                'level' => match ($php->supportStatus()) {
                    'eol' => 'danger', 'ending', 'unknown' => 'warning', default => 'ok'
                },
            ])->values()->all(),
            'ssh' => ['version' => $server->ssh_version, 'pq' => $server->ssh_pq_kex, 'rsa' => $server->ssh_rsa],
            'firewall' => [
                'label' => FirewallStatus::badge($server->firewall_engines)['label'],
                'ufw' => $server->ufw_status ? [
                    'status' => $server->ufw_status, 'incoming' => $server->ufw_default_incoming, 'outgoing' => $server->ufw_default_outgoing,
                ] : null,
            ],
            'exposed' => [
                ...$server->dockerContainers->filter->isExposed()->map(fn ($c) => [
                    'kind' => 'Conteneur Docker', 'name' => $c->name,
                    'sockets' => collect($c->ports)->map(fn ($p) => "{$p['address']}:{$p['port']}")->unique()->values()->all(),
                ])->values()->all(),
                ...$server->nodeApps->filter->isExposed()->map(fn ($a) => [
                    'kind' => 'Application Node', 'name' => $a->label(),
                    'sockets' => collect($a->listen)->map(fn ($s) => "{$s['address']}:{$s['port']}")->unique()->values()->all(),
                ])->values()->all(),
            ],
            'containers' => $server->dockerContainers->sortBy('name')->map(fn (DockerContainer $c) => [
                'name' => $c->name, 'image' => $c->image, 'state' => $c->stateLabel(),
                'running' => $c->image_version ?: DockerContainer::imageDate($c->image_created_at),
                'available' => $c->availableImage()['label'], 'level' => match ($c->imageStatus()['status']) {
                    'up_to_date' => 'ok', 'outdated', 'recreate' => 'warning', default => null,
                },
            ])->values()->all(),
            'review' => $review ? [
                'date' => $date($review->created_at), 'summary' => $review->summary,
                'findings' => collect($review->findings ?? [])->take(15)->all(), 'total' => count($review->findings ?? []),
            ] : null,
        ];
    }

    /**
     * One row per site name: its vhosts (port 80 and 443, often) merged, HTTPS if any of them is, and the certificate
     * that expires first.
     *
     * @return list<array<string, mixed>>
     */
    private static function sites(Server $server, \Closure $date): array
    {
        return $server->sites->groupBy(fn ($site) => $site->server_name ?: '(sans nom)')->sortKeys()->map(function ($vhosts, $name) use ($date) {
            $expires = $vhosts->pluck('cert_expires_at')->filter()->sort()->first();

            return [
                'name' => (string) $name,
                'aliases' => $vhosts->flatMap(fn ($v) => array_filter((array) $v->aliases, 'is_string'))->unique()->sort()->values()->all(),
                'https' => $vhosts->contains(fn ($v) => (bool) $v->https),
                'cert_expires' => $date($expires),
                'cert_level' => self::certLevel($expires),
                'type' => $vhosts->pluck('type')->filter()->unique()->implode(', '),
            ];
        })->values()->all();
    }

    private static function certLevel(?CarbonInterface $expires): ?string
    {
        return match (true) {
            $expires === null => null,
            $expires->isPast() => 'danger',
            $expires->lt(now()->addDays(21)) => 'warning',
            default => 'ok',
        };
    }

    /** @return list<array{key: string, label: string, level: string, text: string}> */
    private static function checks(Server $server): array
    {
        $checks = [];
        $add = function (string $key, string $label, string $level, string $text) use (&$checks) {
            $checks[] = compact('key', 'label', 'level', 'text');
        };

        $silent = $server->last_seen_at === null || $server->last_seen_at->lt(now()->subHours(self::SILENT_AFTER_HOURS));
        $add('inventory', 'Suivi du serveur', $silent ? 'danger' : 'ok', $silent
            ? 'Le serveur n’a pas envoyé d’inventaire depuis '.($server->last_seen_at?->diffForHumans(syntax: true) ?? 'son enrôlement').' : les informations de ce rapport peuvent être dépassées.'
            : 'Le serveur envoie son inventaire toutes les heures : les informations de ce rapport sont à jour.');

        $security = (int) $server->security_updates_count;
        $pending = (int) $server->updates_count;
        $state = $server->updatesState();
        [$level, $text] = match (true) {
            $state === 'unknown' => ['warning', 'L’état des mises à jour n’est pas encore connu.'],
            $security > 0 => ['danger', "{$security} correctif".($security > 1 ? 's' : '').' de sécurité en attente d’installation.'],
            $pending > 0 => ['warning', "{$pending} mise".($pending > 1 ? 's' : '').' à jour en attente, sans correctif de sécurité.'],
            $state === 'stale' => ['warning', 'Aucune mise à jour connue, mais la liste des paquets disponibles n’a pas été rafraîchie récemment.'],
            default => ['ok', 'Tous les paquets du système sont à jour.'],
        };
        $add('updates', 'Mises à jour', $level, $text);

        if ($server->reboot_required) {
            $add('reboot', 'Redémarrage', 'warning', 'Un redémarrage est nécessaire pour appliquer des mises à jour déjà installées (noyau ou bibliothèques).');
        }

        $statuses = $server->phpVersions->map->supportStatus();
        if ($statuses->isNotEmpty()) {
            [$level, $text] = match (true) {
                $statuses->contains('eol') => ['danger', 'Une version de PHP utilisée n’est plus corrigée : elle ne reçoit plus de correctifs de sécurité.'],
                $statuses->contains('ending') => ['warning', 'Une version de PHP arrive en fin de support dans moins de '.PhpVersions::warningMonths().' mois : prévoir sa mise à niveau.'],
                default => ['ok', 'Les versions de PHP utilisées reçoivent des correctifs de sécurité.'],
            };
            $add('php', 'PHP', $level, $text);
        }

        if ($server->firewall_engines !== null) {
            $badge = FirewallStatus::badge($server->firewall_engines);
            [$level, $text] = match ($badge['color']) {
                'danger' => ['danger', 'Aucun pare-feu ne filtre le trafic entrant.'],
                'warning' => ['warning', 'Seul Fail2Ban est actif : il bloque des attaques répétées mais ne filtre pas l’accès aux services.'],
                default => ['ok', "Un pare-feu filtre le trafic entrant ({$badge['label']})."],
            };
            $add('firewall', 'Pare-feu', $level, $text);
        }

        if ($server->ssh_pq_kex !== null) {
            $add('ssh', 'Accès SSH', $server->ssh_pq_kex ? 'ok' : 'warning', $server->ssh_pq_kex
                ? 'L’accès d’administration chiffre ses échanges avec un algorithme résistant aux ordinateurs quantiques.'
                : 'L’accès d’administration n’utilise pas encore d’échange de clés résistant aux ordinateurs quantiques.');
        }

        $certs = $server->sites->filter(fn ($site) => $site->cert_expires_at !== null)
            ->groupBy('server_name')->map(fn ($vhosts) => $vhosts->pluck('cert_expires_at')->sort()->first());
        if ($certs->isNotEmpty()) {
            $expired = $certs->filter(fn ($at) => $at->isPast())->keys()->sort()->values();
            $soon = $certs->filter(fn ($at) => ! $at->isPast() && $at->lt(now()->addDays(21)))->keys()->sort()->values();
            [$level, $text] = match (true) {
                $expired->isNotEmpty() => ['danger', 'Certificat expiré : '.$expired->implode(', ').'. Les visiteurs voient une alerte de sécurité dans leur navigateur.'],
                $soon->isNotEmpty() => ['warning', 'Certificat à renouveler dans moins de trois semaines : '.$soon->implode(', ').'.'],
                default => ['ok', 'Les certificats des sites sécurisés sont valides.'],
            };
            $add('certificates', 'Certificats', $level, $text);
        }

        $behind = $server->dockerContainers->filter(fn ($c) => in_array($c->imageStatus()['status'], ['outdated', 'recreate'], true))->count();
        if ($server->dockerContainers->isNotEmpty()) {
            $add('docker', 'Conteneurs', $behind > 0 ? 'warning' : 'ok', $behind > 0
                ? "{$behind} conteneur".($behind > 1 ? 's tournent' : ' tourne').' sur une image dont une version plus récente est disponible.'
                : 'Les conteneurs tournent sur la dernière version de leur image, ou leur état n’est pas vérifiable.');
        }

        return $checks;
    }

    /** A PNG or JPEG of the private disk as a data URI (dompdf never fetches anything), else null. */
    private static function image(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $bytes = Storage::disk('local')->get($path);
        $mime = match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            default => null,
        };

        return $mime && strlen($bytes) <= 1024 * 1024 ? "data:{$mime};base64,".base64_encode($bytes) : null;
    }
}
