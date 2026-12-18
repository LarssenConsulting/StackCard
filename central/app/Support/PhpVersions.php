<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Installed PHP branches of a server and how long they stay fixed, derived from sections the agent already
 * sends (agent ≥ 0.5): `packages` (what dpkg installed), `php` (which SAPI runs, exact version), `apt_sources`
 * (where the package comes from, Ubuntu Pro) and the Ubuntu release of `server.os`.
 *
 * A package from the Ubuntu archive is fixed by Canonical until its Ubuntu release (or ESM) ends, whatever
 * php.net says; any other package follows php.net. Dates come from config/php_support.php.
 */
final class PhpVersions
{
    /** phpX.Y-<sapi>, libapache2-mod-phpX.Y, libphpX.Y-embed; `common` marks the branch without a SAPI. */
    private const PACKAGE = '/\A(?:php(?<php>\d+\.\d+)-(?<sapi>common|cli|fpm|cgi|phpdbg)|libapache2-mod-php(?<mod>\d+\.\d+)|libphp(?<embed>\d+\.\d+)-embed)\z/';

    /** Exact PHP version as php -i states it (8.3.6, 8.4.0RC1): nothing else leaves. */
    private const EXACT = '/\A\d+\.\d+\.\d+[A-Za-z0-9.~+-]{0,40}\z/';

    /** Debian package version (epoch, upstream, revision): the characters Debian allows. */
    private const PACKAGE_VERSION = '/\A[A-Za-z0-9.+~:-]{1,255}\z/';

    /** SAPIs whose state the `php` section reports. */
    private const PROBED = ['cli', 'fpm', 'apache2'];

    /** Order of the SAPIs in a row. */
    public const SAPIS = ['cli', 'fpm', 'apache2', 'cgi', 'phpdbg', 'embed'];

    public const STATUSES = [
        'eol' => ['label' => 'obsolète', 'color' => 'danger'],
        'ending' => ['label' => 'fin proche', 'color' => 'warning'],
        'supported' => ['label' => 'supportée', 'color' => 'success'],
        'unknown' => ['label' => 'support inconnu', 'color' => 'gray'],
    ];

    public const ORIGINS = [
        'ubuntu' => 'Ubuntu',
        'ppa' => 'PPA (sury.org)',
        'other' => 'autre dépôt',
        'unknown' => 'inconnue',
    ];

    public const BASES = [
        'php' => 'php.net',
        'ubuntu' => 'support Ubuntu',
        'ubuntu_esm' => 'Ubuntu Pro (ESM)',
    ];

    /**
     * One row per installed branch, sorted by version.
     *
     * @return array<int, array{branch: string, php_version: ?string, package_version: ?string, sapis: array<int, array{sapi: string, package: ?string, version: ?string, active: ?bool}>, origin: string, origin_detail: ?string, support_basis: string, supported_until: ?string}>
     */
    public static function derive(array $packages, ?array $aptSources, ?array $php, ?string $os): array
    {
        $branches = [];
        foreach ($packages as $row) {
            $package = is_array($row) && is_string($row['package'] ?? null) ? $row['package'] : '';
            if (! preg_match(self::PACKAGE, $package, $m, PREG_UNMATCHED_AS_NULL)) {
                continue;
            }
            $branch = $m['php'] ?? $m['mod'] ?? $m['embed'];
            $sapi = $m['php'] !== null ? $m['sapi'] : ($m['mod'] !== null ? 'apache2' : 'embed');
            $version = is_string($row['version'] ?? null) && preg_match(self::PACKAGE_VERSION, $row['version']) ? $row['version'] : null;
            $branches[$branch]['packages'][$package] = $version;
            if ($sapi !== 'common') {
                $branches[$branch]['sapis'][$sapi] = ['sapi' => $sapi, 'package' => $package, 'version' => $version, 'active' => null];
            }
        }

        $probed = self::probed($php);
        $release = preg_match('/Ubuntu (\d{2}\.\d{2})/', (string) $os, $m) ? $m[1] : null;
        $esm = self::esmInfra($aptSources);
        $origins = self::packageOrigins($aptSources);

        $rows = [];
        foreach ($branches as $branch => $found) {
            $branch = (string) $branch;
            $sapis = $found['sapis'] ?? [];
            foreach (self::PROBED as $sapi) {
                $state = $probed[$branch][$sapi] ?? null;
                if ($state === null) {
                    continue;
                }
                // The binary answered (or Apache loads the module) without a package of its own name: still installed.
                if (! isset($sapis[$sapi]) && ($state['php_version'] !== null || $state['active'] === true)) {
                    $sapis[$sapi] = ['sapi' => $sapi, 'package' => null, 'version' => null, 'active' => null];
                }
                if (isset($sapis[$sapi])) {
                    $sapis[$sapi]['active'] = $state['active'];
                }
            }
            uksort($sapis, fn (string $a, string $b) => array_search($a, self::SAPIS, true) <=> array_search($b, self::SAPIS, true));

            $packageVersion = $found['packages']["php{$branch}-common"]
                ?? collect($sapis)->pluck('version')->filter()->first();
            [$origin, $detail] = self::origin($branch, $packageVersion, $origins);
            [$basis, $until] = self::support($branch, $origin, $release, $esm);

            $rows[] = [
                'branch' => $branch,
                'php_version' => self::exactVersion($branch, $probed[$branch] ?? [], $packageVersion),
                'package_version' => $packageVersion,
                'sapis' => array_values($sapis),
                'origin' => $origin,
                'origin_detail' => $detail,
                'support_basis' => $basis,
                'supported_until' => $until,
            ];
        }
        usort($rows, fn (array $a, array $b) => version_compare($a['branch'], $b['branch']));

        return $rows;
    }

    /** Branch of a package that carries PHP itself (php8.3-fpm → 8.3); null for an extension or anything else. */
    public static function branchOf(string $package): ?string
    {
        return preg_match(self::PACKAGE, $package, $m, PREG_UNMATCHED_AS_NULL) ? $m['php'] ?? $m['mod'] ?? $m['embed'] : null;
    }

    /** `eol`, `ending`, `supported` or `unknown`, as of today. */
    public static function status(?CarbonInterface $until): string
    {
        if ($until === null) {
            return 'unknown';
        }
        $today = now()->startOfDay();

        return match (true) {
            $until->lt($today) => 'eol',
            $until->lt($today->copy()->addMonths(self::warningMonths())) => 'ending',
            default => 'supported',
        };
    }

    public static function warningMonths(): int
    {
        return max(0, (int) config('php_support.warning_months', 6));
    }

    /** Dates for the list filters: a support end before eolBefore() is past, before endingBefore() is near. */
    public static function eolBefore(): string
    {
        return now()->startOfDay()->toDateString();
    }

    public static function endingBefore(): string
    {
        return now()->startOfDay()->addMonths(self::warningMonths())->toDateString();
    }

    /** @return array<string, array<string, array{active: ?bool, php_version: ?string}>> */
    private static function probed(?array $php): array
    {
        $result = [];
        foreach (is_array($php['versions'] ?? null) ? $php['versions'] : [] as $entry) {
            if (! is_array($entry) || ! is_string($entry['version'] ?? null) || ! is_array($entry['sapis'] ?? null)) {
                continue;
            }
            foreach (self::PROBED as $sapi) {
                $state = $entry['sapis'][$sapi] ?? null;
                if (! is_array($state)) {
                    continue;
                }
                $version = $state['php_version'] ?? null;
                $result[$entry['version']][$sapi] = [
                    'active' => is_bool($state['active'] ?? null) ? $state['active'] : null,
                    'php_version' => is_string($version) && preg_match(self::EXACT, $version) ? $version : null,
                ];
            }
        }

        return $result;
    }

    /** What php -i says (CLI first, then FPM), else the upstream part of the package version. */
    private static function exactVersion(string $branch, array $probed, ?string $packageVersion): ?string
    {
        foreach (['cli', 'fpm'] as $sapi) {
            $version = $probed[$sapi]['php_version'] ?? null;
            if ($version !== null && str_starts_with($version, "{$branch}.")) {
                return $version;
            }
        }
        if ($packageVersion === null) {
            return null;
        }
        $upstream = explode('-', preg_replace('/\A\d+:/', '', $packageVersion), 2)[0];

        return str_starts_with($upstream, "{$branch}.") && preg_match(self::EXACT, $upstream) ? $upstream : null;
    }

    /** @return array<string, array<int, array{uri: string, suite: string}>> package => origins of its installed version */
    private static function packageOrigins(?array $aptSources): array
    {
        $result = [];
        foreach (is_array($aptSources['origins'] ?? null) ? $aptSources['origins'] : [] as $entry) {
            if (! is_array($entry) || ! is_string($entry['package'] ?? null) || ! is_array($entry['origins'] ?? null)) {
                continue;
            }
            foreach ($entry['origins'] as $origin) {
                if (is_array($origin) && is_string($origin['uri'] ?? null)) {
                    $result[$entry['package']][] = ['uri' => $origin['uri'], 'suite' => is_string($origin['suite'] ?? null) ? $origin['suite'] : ''];
                }
            }
        }

        return $result;
    }

    /**
     * `ubuntu`, `ppa`, `other` or `unknown`, with the repository it was read from. The repository named by
     * apt-cache policy wins; an Ubuntu mirror or a package no repository offers any more falls back on the
     * version string (Ubuntu builds carry `NubuntuN`, Ondřej Surý's `deb.sury.org`).
     *
     * @return array{0: string, 1: ?string}
     */
    private static function origin(string $branch, ?string $packageVersion, array $origins): array
    {
        if ($packageVersion !== null && str_contains($packageVersion, 'deb.sury.org')) {
            return ['ppa', null];
        }
        $found = [];
        foreach ($origins as $package => $list) {
            if (! preg_match(self::PACKAGE, (string) $package, $m, PREG_UNMATCHED_AS_NULL)
                || ($m['php'] ?? $m['mod'] ?? $m['embed']) !== $branch) {
                continue;
            }
            foreach ($list as $origin) {
                $kind = self::repository($origin['uri']);
                $found[$kind] ??= mb_substr(trim($origin['uri'].' '.$origin['suite']), 0, 255);
            }
        }
        foreach (['ppa', 'ubuntu'] as $kind) {
            if (isset($found[$kind])) {
                return [$kind, $found[$kind]];
            }
        }
        if ($packageVersion !== null && preg_match('/\dubuntu\d/', $packageVersion)) {
            return ['ubuntu', $found['other'] ?? null];
        }

        return isset($found['other']) ? ['other', $found['other']] : ['unknown', null];
    }

    private static function repository(string $uri): string
    {
        $host = strtolower((string) parse_url($uri, PHP_URL_HOST));

        return match (true) {
            str_starts_with($host, 'ppa.launchpad'), $host === 'sury.org', str_ends_with($host, '.sury.org') => 'ppa',
            $host === 'ubuntu.com', str_ends_with($host, '.ubuntu.com') => 'ubuntu',
            default => 'other',
        };
    }

    /** Ubuntu Pro attached with esm-infra enabled: main packages (PHP among them) are fixed through ESM. */
    private static function esmInfra(?array $aptSources): bool
    {
        $pro = is_array($aptSources['pro'] ?? null) ? $aptSources['pro'] : [];
        if (($pro['attached'] ?? null) !== true || ! is_array($pro['services'] ?? null)) {
            return false;
        }
        foreach ($pro['services'] as $service) {
            if (is_array($service) && ($service['name'] ?? null) === 'esm-infra' && ($service['status'] ?? null) === 'enabled') {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: ?string} basis and last day of support (Y-m-d) */
    private static function support(string $branch, string $origin, ?string $release, bool $esm): array
    {
        if ($origin === 'ubuntu') {
            $dates = $release !== null ? ((array) config('php_support.ubuntu'))[$release] ?? null : null;
            if ($esm && isset($dates['esm'])) {
                return ['ubuntu_esm', $dates['esm']];
            }

            return ['ubuntu', $dates['standard'] ?? null];
        }

        return ['php', ((array) config('php_support.php'))[$branch] ?? null];
    }
}
