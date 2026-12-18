<?php

namespace App\Support;

use App\Models\PackageChange;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Package history: what changed in dpkg between two packages sections of a server, and its CSV export.
 *
 * The rows come from an agent: a name or version that dpkg would not accept is dropped, so no formula,
 * markup or Jinja reaches a screen, a spreadsheet or Ansible through them.
 */
final class PackageHistory
{
    private const PACKAGE = '/\A[a-z0-9][a-z0-9+.-]{0,254}\z/';

    private const ARCH = '/\A[a-z0-9-]{1,32}\z/';

    private const VERSION = '/\A[A-Za-z0-9.+~:-]{1,255}\z/';

    /**
     * The components shown on the server sheet and the packages that make them (SQL LIKE patterns on the
     * package name). `php%.%` keeps the branch packages (php8.3-fpm) and leaves phpmyadmin out.
     */
    public const COMPONENTS = [
        'kernel' => ['label' => 'Noyau', 'packages' => ['linux-%']],
        'apache' => ['label' => 'Apache', 'packages' => ['apache2', 'apache2-%']],
        'mysql' => ['label' => 'MySQL / MariaDB', 'packages' => ['mysql-%', 'mariadb-%', 'galera-%']],
        'docker' => ['label' => 'Docker', 'packages' => ['docker%', 'containerd%', 'runc']],
        'openssh' => ['label' => 'OpenSSH', 'packages' => ['openssh-%']],
        'php' => ['label' => 'PHP', 'packages' => ['php-%', 'php%.%', 'libapache2-mod-php%', 'libphp%']],
        'firewall' => ['label' => 'Pare-feu', 'packages' => ['ufw', 'nftables', 'iptables', 'fail2ban']],
    ];

    /** Restrict $query to the packages of the given components (unknown keys are ignored). */
    public static function forComponents(Builder $query, array $components): Builder
    {
        $patterns = collect($components)->flatMap(fn ($key) => self::COMPONENTS[$key]['packages'] ?? [])->all();

        return $patterns === [] ? $query : $query->where(function (Builder $q) use ($patterns) {
            foreach ($patterns as $pattern) {
                $q->orWhere('package', 'like', $pattern);
            }
        });
    }

    /** Columns the export offers, in this order. */
    public const COLUMNS = [
        'server' => 'Serveur',
        'slug' => 'Slug',
        'address' => 'Adresse',
        'detected_at' => 'Date de détection',
        'installed_at' => 'Date d’installation (dpkg)',
        'package' => 'Paquet',
        'arch' => 'Architecture',
        'change' => 'Changement',
        'from_version' => 'Version avant',
        'to_version' => 'Version après',
        'security' => 'Sécurité',
    ];

    /**
     * Changes from $before to $after (packages section data). $upgrades is the `upgrades` list of the APT report
     * known before $after: an upgrade to its candidate version takes its `security` flag, any other is unknown.
     *
     * @return list<array{package: string, arch: string, change: string, from_version: ?string, to_version: ?string, security: ?bool, installed_at: ?string}>
     */
    public static function diff(array $before, array $after, ?array $upgrades): array
    {
        $old = self::index($before);
        $new = self::index($after);
        $flags = [];
        foreach ($upgrades ?? [] as $row) {
            if (is_array($row) && is_string($row['package'] ?? null) && is_string($row['candidate'] ?? null) && is_bool($row['security'] ?? null)) {
                $flags[($row['package']).':'.($row['arch'] ?? '').':'.$row['candidate']] = $row['security'];
            }
        }

        $changes = [];
        foreach ($new as $key => $row) {
            $from = $old[$key]['version'] ?? null;
            if ($from === $row['version']) {
                continue;
            }
            $change = match (true) {
                $from === null => 'installed',
                DebianVersion::compare($row['version'], $from) > 0 => 'upgraded',
                default => 'downgraded',
            };
            $changes[] = [
                'package' => $row['package'], 'arch' => $row['arch'], 'change' => $change,
                'from_version' => $from, 'to_version' => $row['version'],
                'security' => $change === 'upgraded' ? ($flags["{$key}:{$row['version']}"] ?? null) : null,
                'installed_at' => $row['installed_at'],
            ];
        }
        foreach (array_diff_key($old, $new) as $row) {
            $changes[] = [
                'package' => $row['package'], 'arch' => $row['arch'], 'change' => 'removed',
                'from_version' => $row['version'], 'to_version' => null, 'security' => null, 'installed_at' => null,
            ];
        }
        usort($changes, fn (array $a, array $b) => [$a['package'], $a['arch']] <=> [$b['package'], $b['arch']]);

        return $changes;
    }

    /** @return array<string, array{package: string, arch: string, version: string, installed_at: ?string}> by package:arch */
    private static function index(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            [$package, $arch, $version] = [$row['package'] ?? null, $row['arch'] ?? null, $row['version'] ?? null];
            if (! is_string($package) || ! is_string($arch) || ! is_string($version)
                || ! preg_match(self::PACKAGE, $package) || ! preg_match(self::ARCH, $arch) || ! preg_match(self::VERSION, $version)) {
                continue;
            }
            $installedAt = null;
            if (is_string($row['installed_at'] ?? null)) {
                try {
                    $installedAt = Carbon::parse($row['installed_at'])->utc()->toDateTimeString();
                } catch (\Throwable) {
                }
            }
            $result["{$package}:{$arch}"] = ['package' => $package, 'arch' => $arch, 'version' => $version, 'installed_at' => $installedAt];
        }

        return $result;
    }

    /**
     * The changes matching the export filters, newest first: `servers` and `tags` (ids; empty = every server),
     * `components` (COMPONENTS keys; empty = every package),
     * `from` / `to` (Y-m-d, in the display timezone, both included), `changes`, `package` (part of the name),
     * `security_only`.
     */
    public static function query(array $filters): Builder
    {
        $timezone = DisplaySettings::timezone();
        $query = PackageChange::query()->with('server');
        if (! empty($filters['servers'])) {
            $query->whereIn('server_id', $filters['servers']);
        }
        if (! empty($filters['tags'])) {
            $query->whereHas('server.tags', fn (Builder $q) => $q->whereIn('tags.id', $filters['tags']));
        }
        if (! empty($filters['from'])) {
            $query->where('detected_at', '>=', Carbon::parse($filters['from'], $timezone)->startOfDay()->utc());
        }
        if (! empty($filters['to'])) {
            $query->where('detected_at', '<=', Carbon::parse($filters['to'], $timezone)->endOfDay()->utc());
        }
        if (! empty($filters['components'])) {
            self::forComponents($query, (array) $filters['components']);
        }
        if (! empty($filters['changes'])) {
            $query->whereIn('change', $filters['changes']);
        }
        if (filled($filters['package'] ?? null)) {
            $query->where('package', 'like', '%'.addcslashes((string) $filters['package'], '%_\\').'%');
        }
        if (! empty($filters['security_only'])) {
            $query->where('security', true);
        }

        return $query->orderByDesc('detected_at')->orderBy('server_id')->orderBy('package')->orderBy('id');
    }

    /**
     * The export rows, keyed by the chosen columns (`columns`, in the order of COLUMNS).
     *
     * @return \Generator<int, array<string, string>>
     */
    public static function rows(array $filters): \Generator
    {
        $columns = array_values(array_intersect(array_keys(self::COLUMNS), $filters['columns'] ?? []));
        foreach (self::query($filters)->lazy(500) as $change) {
            yield array_combine($columns, array_map(fn (string $column) => self::value($change, $column), $columns));
        }
    }

    /** UTF-8 CSV with a BOM and `;` separators, as a French spreadsheet opens it without an import step. */
    public static function csv(array $filters): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        $columns = array_values(array_intersect(array_keys(self::COLUMNS), $filters['columns'] ?? []));
        fputcsv($out, array_map(fn (string $column) => self::COLUMNS[$column], $columns), ';', '"', '', "\r\n");
        foreach (self::rows($filters) as $row) {
            fputcsv($out, array_map(self::cell(...), array_values($row)), ';', '"', '', "\r\n");
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private static function value(PackageChange $change, string $column): string
    {
        $date = fn (?\DateTimeInterface $at) => $at === null ? ''
            : Carbon::instance($at)->setTimezone(DisplaySettings::timezone())->format('Y-m-d H:i');

        return match ($column) {
            'server' => (string) $change->server?->name,
            'slug' => (string) $change->server?->slug,
            'address' => (string) $change->server?->effectiveAddress(),
            'detected_at' => $date($change->detected_at),
            'installed_at' => $date($change->installed_at),
            'change' => PackageChange::label($change->change),
            'security' => match ($change->security) {
                true => 'oui',
                false => 'non',
                null => '',
            },
            default => (string) $change->{$column},
        };
    }

    /** A cell a spreadsheet would read as a formula (a server name typed by an admin) is quoted. */
    private static function cell(string $value): string
    {
        return $value !== '' && str_contains('=+-@', $value[0]) || str_starts_with($value, "\t") || str_starts_with($value, "\r")
            ? "'".$value : $value;
    }
}
