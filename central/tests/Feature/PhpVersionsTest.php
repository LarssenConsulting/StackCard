<?php

use App\Models\Server;
use App\Support\PhpVersions;
use Illuminate\Support\Carbon;

/*
 * Installed PHP branches and their end of support, derived from the packages, php and apt_sources sections.
 * A package from the Ubuntu archive follows its Ubuntu release, anything else follows php.net.
 */

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-12-05 12:00:00', 'UTC')));

function phpPackage(string $package, string $version): array
{
    return ['package' => $package, 'version' => $version, 'arch' => 'amd64', 'source_package' => $package,
        'source_version' => $version, 'status' => 'ii', 'installed_at' => null];
}

/** Post the fixture with its sections rewritten by $change. */
function ingestPhp($test, string $token, ?callable $change = null): void
{
    app('auth')->forgetGuards();
    $test->withToken($token)->postJson('/api/v1/inventory', snapshotFixture($change))->assertOk();
}

/** A 22.04 server running PHP 8.1 from Ondřej Surý's PPA (CGI and mod_php) and 9.9 from nowhere known. */
function ppaServer(array $s): array
{
    $s['server']['os'] = 'Ubuntu 22.04.5 LTS';
    $s['sections']['packages']['data'] = [
        phpPackage('libapache2-mod-php8.1', '8.1.31-1+ubuntu22.04.1+deb.sury.org+1'),
        phpPackage('php8.1-cgi', '8.1.31-1+ubuntu22.04.1+deb.sury.org+1'),
        phpPackage('php8.1-common', '8.1.31-1+ubuntu22.04.1+deb.sury.org+1'),
        phpPackage('php8.1-fpm', '8.1.31-1+ubuntu22.04.1+deb.sury.org+1'),
        phpPackage('php8.1-mysql', '8.1.31-1+ubuntu22.04.1+deb.sury.org+1'),
        phpPackage('php-common', '2:93'),
        phpPackage('php9.9-cli', '9.9.0-1'),
    ];
    $s['sections']['packages']['sha256'] = str_repeat('a', 64);
    $s['sections']['php']['data']['versions'] = [[
        'version' => '8.1',
        'sapis' => [
            'cli' => ['active' => false, 'php_version' => null],
            'fpm' => ['active' => true, 'php_version' => '8.1.31'],
            'apache2' => ['active' => false, 'php_version' => null],
        ],
        'pools' => [],
    ]];
    $s['sections']['php']['sha256'] = str_repeat('a', 64);

    return $s;
}

it('lists the branch of the fixture with its SAPIs, exact version and Ubuntu support', function () {
    [$server, $token] = enrolledServer();
    ingestPhp($this, $token);

    $rows = $server->phpVersions()->orderBy('id')->get();
    expect($rows)->toHaveCount(1);
    $row = $rows->first();
    expect($row->branch)->toBe('8.3')
        ->and($row->php_version)->toBe('8.3.6')
        ->and($row->package_version)->toBe('8.3.6-0ubuntu0.24.04.2')
        // php8.3-cli is not in the fixture's packages, but php -i answered: the CLI is installed.
        ->and($row->sapis)->toBe([
            ['sapi' => 'cli', 'package' => null, 'version' => null, 'active' => true],
            ['sapi' => 'fpm', 'package' => 'php8.3-fpm', 'version' => '8.3.6-0ubuntu0.24.04.2', 'active' => true],
        ])
        ->and($row->origin)->toBe('ubuntu')
        ->and($row->support_basis)->toBe('ubuntu')
        ->and($row->supported_until->toDateString())->toBe('2029-04-30')
        ->and($row->supportStatus())->toBe('supported');
});

it('follows php.net for a PPA package and lists every SAPI package, CGI and mod_php included', function () {
    [$server, $token] = enrolledServer();
    ingestPhp($this, $token, fn (array $s) => ppaServer($s));

    [$php81, $php99] = $server->phpVersions()->orderBy('id')->get()->all();
    expect($php81->branch)->toBe('8.1')
        ->and($php81->origin)->toBe('ppa')
        ->and($php81->support_basis)->toBe('php')
        ->and($php81->supported_until->toDateString())->toBe('2025-12-31')
        ->and($php81->supportStatus())->toBe('eol')
        ->and($php81->php_version)->toBe('8.1.31')
        ->and(collect($php81->sapis)->pluck('sapi')->all())->toBe(['fpm', 'apache2', 'cgi'])
        ->and(collect($php81->sapis)->pluck('active', 'sapi')->all())->toBe(['fpm' => true, 'apache2' => false, 'cgi' => null])
        // A branch php.net does not list (here 9.9) has no known end.
        ->and($php99->branch)->toBe('9.9')
        ->and($php99->php_version)->toBe('9.9.0')
        ->and($php99->origin)->toBe('unknown')
        ->and($php99->supported_until)->toBeNull()
        ->and($php99->supportStatus())->toBe('unknown');
});

it('gives an Ubuntu package its release end, and ESM when Ubuntu Pro covers it', function () {
    $packages = [phpPackage('php8.1-cli', '8.1.2-1ubuntu2.20'), phpPackage('php8.1-common', '8.1.2-1ubuntu2.20')];
    $apt = ['origins' => [[
        'package' => 'php8.1-common', 'version' => '8.1.2-1ubuntu2.20',
        'origins' => [['uri' => 'http://archive.ubuntu.com/ubuntu', 'suite' => 'jammy-updates']],
    ]], 'pro' => ['attached' => false, 'services' => []]];

    $row = PhpVersions::derive($packages, $apt, null, 'Ubuntu 22.04.5 LTS')[0];
    expect($row['origin'])->toBe('ubuntu')
        ->and($row['origin_detail'])->toBe('http://archive.ubuntu.com/ubuntu jammy-updates')
        ->and($row['support_basis'])->toBe('ubuntu')
        ->and($row['supported_until'])->toBe('2027-04-30')
        // Fewer than six months to go.
        ->and(PhpVersions::status(Carbon::parse($row['supported_until'])))->toBe('ending');

    $apt['pro'] = ['attached' => true, 'services' => [['name' => 'esm-infra', 'status' => 'enabled']]];
    $row = PhpVersions::derive($packages, $apt, null, 'Ubuntu 22.04.5 LTS')[0];
    expect($row['support_basis'])->toBe('ubuntu_esm')
        ->and($row['supported_until'])->toBe('2032-04-30');
});

it('recognises an Ubuntu build from a mirror by its version, and a PPA by its repository', function () {
    $mirror = ['origins' => [['package' => 'php8.3-cli', 'version' => '8.3.6-0ubuntu0.24.04.3',
        'origins' => [['uri' => 'http://mirror.example.net/ubuntu', 'suite' => 'noble-updates']]]]];
    $row = PhpVersions::derive([phpPackage('php8.3-cli', '8.3.6-0ubuntu0.24.04.3')], $mirror, null, 'Ubuntu 24.04.1 LTS')[0];
    expect($row['origin'])->toBe('ubuntu')
        ->and($row['origin_detail'])->toBe('http://mirror.example.net/ubuntu noble-updates');

    $ppa = ['origins' => [['package' => 'php8.4-fpm', 'version' => '8.4.1-2',
        'origins' => [['uri' => 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu', 'suite' => 'noble/main']]]]];
    $row = PhpVersions::derive([phpPackage('php8.4-fpm', '8.4.1-2')], $ppa, null, 'Ubuntu 24.04.1 LTS')[0];
    expect($row['origin'])->toBe('ppa')
        ->and($row['support_basis'])->toBe('php')
        ->and($row['supported_until'])->toBe('2028-12-31');

    $other = ['origins' => [['package' => 'php8.4-fpm', 'version' => '8.4.1-2',
        'origins' => [['uri' => 'https://repo.example.org/php', 'suite' => 'stable']]]]];
    expect(PhpVersions::derive([phpPackage('php8.4-fpm', '8.4.1-2')], $other, null, null)[0]['origin'])->toBe('other');
});

it('drops values that are not versions instead of storing agent text', function () {
    $rows = PhpVersions::derive([
        phpPackage('php8.3-cli', '{{ lookup("pipe", "id") }}'),
        ['package' => 'php8.2-cli'],
        'garbage',
        phpPackage('php8.3-fpm', '8.3.6-0ubuntu0.24.04.2'),
    ], null, ['versions' => [['version' => '8.3', 'sapis' => ['cli' => ['active' => true, 'php_version' => '8.3.6 <b>']]]]], null);

    expect(collect($rows)->pluck('branch')->all())->toBe(['8.2', '8.3'])
        ->and($rows[1]['sapis'][0])->toBe(['sapi' => 'cli', 'package' => 'php8.3-cli', 'version' => null, 'active' => true])
        // php -i's value was not a version: the package version gives it.
        ->and($rows[1]['php_version'])->toBe('8.3.6');
});

it('keeps the last rows when packages fails, and knows nothing before a first valid packages section', function () {
    $failed = function (array $s) {
        $s['sections']['packages'] = ['collected_at' => $s['collected_at'], 'sha256' => null, 'error' => 'timeout', 'source_errors' => [], 'data' => null];

        return $s;
    };
    [$server, $token] = enrolledServer();
    ingestPhp($this, $token, $failed);
    expect($server->phpVersions()->count())->toBe(0);

    ingestPhp($this, $token);
    expect($server->phpVersions()->pluck('branch')->all())->toBe(['8.3']);

    ingestPhp($this, $token, $failed);
    expect($server->phpVersions()->pluck('branch')->all())->toBe(['8.3']);
});

it('replaces the rows when PHP is removed, and leaves them alone for an agent without sections', function () {
    [$server, $token] = enrolledServer();
    ingestPhp($this, $token);
    ingestPhp($this, $token, function (array $s) {
        $s['sections']['packages']['data'] = [phpPackage('apache2', '2.4.58-1ubuntu8.5')];
        $s['sections']['packages']['sha256'] = str_repeat('b', 64);

        return $s;
    });
    expect($server->phpVersions()->count())->toBe(0);

    ingestPhp($this, $token);
    ingestPhp($this, $token, function (array $s) {
        unset($s['sections']);

        return $s;
    });
    expect(Server::find($server->id)->phpVersions()->count())->toBe(1);
});

it('serves the branches to the read API, per server and for the fleet', function () {
    [$server, $token] = enrolledServer();
    ingestPhp($this, $token, fn (array $s) => ppaServer($s));
    [$other, $otherToken] = enrolledServer('web02', 'def456');
    ingestPhp($this, $otherToken);
    [, $read] = readClient();

    $one = readApi($this, $read, "servers/{$server->slug}/php")->assertOk()->json('data');
    expect($one['slug'])->toBe($server->slug)
        ->and($one['packages_collected_at'])->not->toBeNull()
        ->and($one['versions'][0])->toBe([
            'branch' => '8.1',
            'php_version' => '8.1.31',
            'package_version' => '8.1.31-1+ubuntu22.04.1+deb.sury.org+1',
            'sapis' => [
                ['sapi' => 'fpm', 'package' => 'php8.1-fpm', 'version' => '8.1.31-1+ubuntu22.04.1+deb.sury.org+1', 'active' => true],
                ['sapi' => 'apache2', 'package' => 'libapache2-mod-php8.1', 'version' => '8.1.31-1+ubuntu22.04.1+deb.sury.org+1', 'active' => false],
                ['sapi' => 'cgi', 'package' => 'php8.1-cgi', 'version' => '8.1.31-1+ubuntu22.04.1+deb.sury.org+1', 'active' => null],
            ],
            'origin' => 'ppa',
            'origin_detail' => null,
            'support_basis' => 'php',
            'supported_until' => '2025-12-31',
            'support_status' => 'eol',
        ]);

    expect(readApi($this, $read, "servers/{$other->slug}")->json('data.php_versions.0.branch'))->toBe('8.3');

    $eol = readApi($this, $read, 'php?status=eol')->assertOk()->json('data');
    expect(collect($eol)->map(fn ($row) => $row['slug'].' '.$row['branch'])->all())->toBe(["{$server->slug} 8.1"]);
    expect(collect(readApi($this, $read, 'php?branch=8.3')->json('data'))->pluck('slug')->all())->toBe([$other->slug])
        ->and(collect(readApi($this, $read, 'php?status=unknown')->json('data'))->pluck('branch')->all())->toBe(['9.9'])
        ->and(count(readApi($this, $read, 'php')->json('data')))->toBe(3);
    readApi($this, $read, 'php?status=dead')->assertStatus(422);
    readApi($this, $read, 'php?branch=8')->assertStatus(422);
});

it('refuses the PHP routes to an agent token', function () {
    [$server, $token] = enrolledServer();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/php')->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson("/api/v1/servers/{$server->slug}/php")->assertForbidden();
});

it('puts the branches and the end of support into the Ansible inventory', function () {
    [$server, $token] = enrolledServer();
    ingestPhp($this, $token, fn (array $s) => ppaServer($s));
    [, $read] = readClient();

    $inventory = readApi($this, $read, 'inventory/ansible')->assertOk()->json();
    expect($inventory['_meta']['hostvars'][$server->slug]['stackcard_php_versions'])->toBe(['8.1', '9.9'])
        ->and($inventory['_meta']['hostvars'][$server->slug]['stackcard_php_eol'])->toBeTrue()
        ->and($inventory['php_eol']['hosts'])->toBe([$server->slug])
        ->and($inventory['php_8_1']['hosts'])->toBe([$server->slug])
        ->and($inventory['php_9_9']['hosts'])->toBe([$server->slug]);
});
