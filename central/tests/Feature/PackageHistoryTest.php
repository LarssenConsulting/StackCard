<?php

use App\Filament\Pages\PackageHistoryExport;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Livewire\PackageHistoryTable;
use App\Models\PackageChange;
use App\Models\Server;
use App\Models\ServerSection;
use App\Models\Tag;
use App\Support\DebianVersion;
use App\Support\PackageHistory;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/** A packages row as the agent sends it. */
function historyPkg(string $package, string $version, string $arch = 'amd64', ?string $installedAt = null): array
{
    return ['package' => $package, 'version' => $version, 'arch' => $arch, 'source_package' => $package,
        'source_version' => $version, 'status' => 'ii', 'installed_at' => $installedAt];
}

/** The fixture with its packages (and optionally apt_updates upgrades) replaced. */
function historyPackages(array $packages, ?array $upgrades = null): array
{
    return snapshotFixture(function (array $s) use ($packages, $upgrades) {
        $s['sections']['packages']['data'] = $packages;
        $s['sections']['packages']['sha256'] = hash('sha256', json_encode($packages));
        if ($upgrades !== null) {
            $s['sections']['apt_updates']['data']['upgrades'] = $upgrades;
            $s['sections']['apt_updates']['sha256'] = hash('sha256', json_encode($upgrades));
        }

        return $s;
    });
}

function historyPost($test, string $token, array $snapshot): void
{
    app('auth')->forgetGuards();
    $test->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();
}

function historyUpgrade(string $package, string $installed, string $candidate, bool $security): array
{
    return ['package' => $package, 'arch' => 'amd64', 'installed' => $installed, 'candidate' => $candidate,
        'origins' => [$security ? 'noble-security' : 'noble-updates'], 'security' => $security];
}

it('compares Debian versions as dpkg does', function (string $a, string $b, int $expected) {
    expect(DebianVersion::compare($a, $b))->toBe($expected);
})->with([
    ['3.0.13-0ubuntu3.5', '3.0.13-0ubuntu3.4', 1],
    ['2.4.58-1ubuntu8.10', '2.4.58-1ubuntu8.9', 1],
    ['1.0~rc1', '1.0', -1],
    ['1:0.9', '2.0', 1],
    ['1.0', '1.0-0', 0],
    ['8.3.6-0ubuntu0.24.04.2', '8.3.6-0ubuntu0.24.04.2', 0],
    ['2024a-3ubuntu1.1', '2024b-0ubuntu0.24.04.1', -1],
    ['1.0a', '1.0+', -1],
    ['10.0', '9.0', 1],
    ['1.00001', '1.1', 0],
]);

it('records upgrades, installs, removals and downgrades between two inventories', function () {
    $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'UTC'));
    [$server, $token] = enrolledServer();
    historyPost($this, $token, historyPackages([
        historyPkg('libssl3t64', '3.0.13-0ubuntu3.4'),
        historyPkg('tzdata', '2024a-3ubuntu1.1', 'all'),
        historyPkg('curl', '8.5.0-2ubuntu10.5'),
        historyPkg('nano', '7.2-2ubuntu0.1'),
    ], [
        historyUpgrade('libssl3t64', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', true),
    ]));
    expect(PackageChange::count())->toBe(0); // the first inventory is the baseline

    $this->travelTo(Carbon::parse('2026-12-02 09:30:00', 'UTC'));
    historyPost($this, $token, historyPackages([
        historyPkg('libssl3t64', '3.0.13-0ubuntu3.5', installedAt: '2026-12-02T06:10:00Z'),
        historyPkg('tzdata', '2024b-0ubuntu0.24.04.1', 'all'),
        historyPkg('curl', '8.5.0-2ubuntu10.4'),
        historyPkg('htop', '3.3.0-4build1'),
    ]));

    $changes = PackageChange::query()->orderBy('package')->get()
        ->map(fn ($c) => [$c->package, $c->arch, $c->change, $c->from_version, $c->to_version, $c->security])->all();
    expect($changes)->toBe([
        ['curl', 'amd64', 'downgraded', '8.5.0-2ubuntu10.5', '8.5.0-2ubuntu10.4', null],
        ['htop', 'amd64', 'installed', null, '3.3.0-4build1', null],
        ['libssl3t64', 'amd64', 'upgraded', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', true],
        ['nano', 'amd64', 'removed', '7.2-2ubuntu0.1', null, null],
        ['tzdata', 'all', 'upgraded', '2024a-3ubuntu1.1', '2024b-0ubuntu0.24.04.1', null],
    ]);
    $ssl = PackageChange::where('package', 'libssl3t64')->first();
    expect($ssl->server_id)->toBe($server->id)
        ->and($ssl->detected_at->toIso8601String())->toBe('2026-12-02T09:30:00+00:00')
        ->and($ssl->installed_at->toIso8601String())->toBe('2026-12-02T06:10:00+00:00');
});

it('marks an upgrade the last APT report did not flag as security as not security', function () {
    [$server, $token] = enrolledServer();
    historyPost($this, $token, historyPackages([historyPkg('tzdata', '2024a-3ubuntu1.1')], [
        historyUpgrade('tzdata', '2024a-3ubuntu1.1', '2024b-0ubuntu0.24.04.1', false),
    ]));
    historyPost($this, $token, historyPackages([historyPkg('tzdata', '2024b-0ubuntu0.24.04.1')]));

    expect(PackageChange::sole()->security)->toBeFalse();
});

it('records nothing when the packages did not change, and diffs against the last valid section after an error', function () {
    [$server, $token] = enrolledServer();
    $before = historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.5')]);
    historyPost($this, $token, $before);
    historyPost($this, $token, $before);
    expect(PackageChange::count())->toBe(0);

    historyPost($this, $token, snapshotFixture(function (array $s) {
        $s['sections']['packages'] = ['collected_at' => null, 'sha256' => null, 'error' => 'timeout', 'source_errors' => [], 'data' => null];

        return $s;
    }));
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.6')]));

    expect(PackageChange::sole()->only('change', 'from_version', 'to_version'))
        ->toBe(['change' => 'upgraded', 'from_version' => '8.5.0-2ubuntu10.5', 'to_version' => '8.5.0-2ubuntu10.6']);
});

it('drops agent rows whose name or version is not dpkg-shaped', function () {
    [$server, $token] = enrolledServer();
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.5')]));
    historyPost($this, $token, historyPackages([
        historyPkg('curl', '8.5.0-2ubuntu10.5'),
        historyPkg('=HYPERLINK("x")', '1.0'),
        historyPkg('evil', '{{ lookup("pipe", "id") }}'),
    ]));

    expect(PackageChange::count())->toBe(0);
});

it('rebuilds the history from the kept section states, once', function () {
    [$server, $token] = enrolledServer();
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.5')]));
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.6')]));
    PackageChange::query()->delete();

    $this->artisan('discover:backfill-package-changes')->assertSuccessful();
    $this->artisan('discover:backfill-package-changes')->assertSuccessful();

    expect(PackageChange::count())->toBe(1)
        ->and(PackageChange::sole()->server_section_id)
        ->toBe(ServerSection::where('section', 'packages')->orderByDesc('id')->value('id'));
});

it('keeps the history when old section states are pruned', function () {
    [$server, $token] = enrolledServer();
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.5')]));
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.6')]));
    historyPost($this, $token, historyPackages([historyPkg('curl', '8.5.0-2ubuntu10.7')]));
    $this->travel(100)->days();

    $this->artisan('discover:prune-snapshots')->assertSuccessful();

    expect(PackageChange::count())->toBe(2);
});

/** Two servers with a few recorded changes. */
function historyFleet(): array
{
    [$web] = enrolledServer('web01', 'm1');
    [$db] = enrolledServer('db01', 'm2');
    $make = fn (Server $server, string $package, string $change, ?string $from, ?string $to, ?bool $security, string $at) => PackageChange::create([
        'server_id' => $server->id, 'package' => $package, 'arch' => 'amd64', 'change' => $change,
        'from_version' => $from, 'to_version' => $to, 'security' => $security, 'detected_at' => $at,
    ]);
    $make($web, 'libssl3t64', 'upgraded', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', true, '2026-12-02 09:30:00');
    $make($web, 'htop', 'installed', null, '3.3.0-4build1', null, '2026-11-20 10:00:00');
    $make($db, 'mysql-server-8.0', 'upgraded', '8.0.39-0ubuntu0.24.04.2', '8.0.40-0ubuntu0.24.04.1', false, '2026-12-01 03:00:00');

    return [$web, $db];
}

it('lists the history of one server, newest first, with its filters', function () {
    $this->actingAs(plainUser(), 'web');
    [$web, $db] = historyFleet();

    Livewire::test(PackageHistoryTable::class, ['serverId' => $web->id])
        ->assertCanSeeTableRecords(PackageChange::where('server_id', $web->id)->orderByDesc('detected_at')->get(), inOrder: true)
        ->assertCanNotSeeTableRecords(PackageChange::where('server_id', $db->id)->get())
        ->assertSee('3.0.13-0ubuntu3.4')
        ->assertSee('mis à jour')
        ->filterTable('security', true)
        ->assertCanSeeTableRecords(PackageChange::where('package', 'libssl3t64')->get())
        ->assertCanNotSeeTableRecords(PackageChange::where('package', 'htop')->get());
});

it('opens the history in a modal from the server sheet and from the server list', function () {
    $this->actingAs(plainUser(), 'web');
    [$web] = historyFleet();

    Livewire::test(ViewServer::class, ['record' => $web->getRouteKey()])
        ->mountAction('packageHistory')
        ->assertActionMounted('packageHistory')
        ->assertMountedActionModalSee(['Historique des paquets de web01', 'libssl3t64']);

    Livewire::test(ListServers::class)
        ->assertTableActionExists('packageHistory')
        ->mountTableAction('packageHistory', $web)
        ->assertMountedActionModalSee(['Historique des paquets de web01', 'libssl3t64']);
});

it('exports the chosen columns of the chosen servers and period as CSV', function () {
    [$web, $db] = historyFleet();

    $csv = PackageHistory::csv([
        'servers' => [$web->id],
        'from' => '2026-12-01',
        'to' => '2026-12-31',
        'columns' => ['server', 'detected_at', 'package', 'from_version', 'to_version', 'security'],
    ]);

    $lines = array_map(fn (string $line) => str_getcsv($line, ';', '"', ''), explode("\r\n", trim(substr($csv, 3)))); // after the UTF-8 BOM
    expect(substr($csv, 0, 3))->toBe("\xEF\xBB\xBF")
        ->and($lines)->toBe([
            ['Serveur', 'Date de détection', 'Paquet', 'Version avant', 'Version après', 'Sécurité'],
            ['web01', '2026-12-02 10:30', 'libssl3t64', '3.0.13-0ubuntu3.4', '3.0.13-0ubuntu3.5', 'oui'],
        ]);
});

it('filters the export by change type, package, security and tag, every server by default', function () {
    [$web, $db] = historyFleet();
    $tag = Tag::create(['name' => 'Bases', 'slug' => 'bases', 'color' => 'info']);
    $db->tags()->attach($tag);

    $rows = fn (array $filters) => collect(PackageHistory::rows($filters + ['columns' => ['package']]))->pluck('package')->all();

    expect($rows([]))->toBe(['libssl3t64', 'mysql-server-8.0', 'htop'])
        ->and($rows(['changes' => ['installed']]))->toBe(['htop'])
        ->and($rows(['package' => 'mysql']))->toBe(['mysql-server-8.0'])
        ->and($rows(['security_only' => true]))->toBe(['libssl3t64'])
        ->and($rows(['tags' => [$tag->id]]))->toBe(['mysql-server-8.0']);
});

it('neutralises spreadsheet formulas in the CSV', function () {
    [$web] = enrolledServer('=cmd|calc', 'm9');
    PackageChange::create(['server_id' => $web->id, 'package' => 'curl', 'arch' => 'amd64', 'change' => 'installed',
        'to_version' => '1.0', 'detected_at' => '2026-12-02 09:30:00']);

    expect(PackageHistory::csv(['columns' => ['server', 'package']]))->toContain("'=cmd|calc;curl");
});

it('downloads the export from its page', function () {
    $this->actingAs(plainUser(), 'web');
    historyFleet();

    Livewire::test(PackageHistoryExport::class)
        ->fillForm(['columns' => ['server', 'package']])
        ->call('export')
        ->assertHasNoFormErrors()
        ->assertFileDownloaded();
});

it('requires at least one column to export', function () {
    $this->actingAs(plainUser(), 'web');

    Livewire::test(PackageHistoryExport::class)
        ->fillForm(['columns' => []])
        ->call('export')
        ->assertHasFormErrors(['columns' => 'required']);
});

/** One change per component, plus phpmyadmin (not PHP itself). */
function componentFleet(): Server
{
    [$server] = enrolledServer('web01', 'm7');
    foreach (['apache2-bin', 'php8.3-fpm', 'php-common', 'phpmyadmin', 'mariadb-server', 'openssh-server', 'linux-image-6.8.0-50-generic', 'docker-ce', 'nftables'] as $i => $package) {
        PackageChange::create(['server_id' => $server->id, 'package' => $package, 'arch' => 'amd64', 'change' => 'upgraded',
            'from_version' => '1.0', 'to_version' => '1.1', 'detected_at' => Carbon::parse('2026-12-01')->addHours($i)]);
    }

    return $server;
}

it('narrows the history to the packages of one component', function (string $component, array $packages) {
    componentFleet();

    expect(PackageHistory::query(['components' => [$component]])->pluck('package')->sort()->values()->all())->toBe($packages);
})->with([
    ['apache', ['apache2-bin']],
    ['php', ['php-common', 'php8.3-fpm']],
    ['mysql', ['mariadb-server']],
    ['openssh', ['openssh-server']],
    ['kernel', ['linux-image-6.8.0-50-generic']],
    ['docker', ['docker-ce']],
    ['firewall', ['nftables']],
]);

it('opens the history of one component from its line on the server sheet', function () {
    $this->actingAs(plainUser(), 'web');
    $server = componentFleet();

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->mountAction(TestAction::make('history_apache')->schemaComponent('apache_version', 'infolist'))
        ->assertMountedActionModalSee(['Historique Apache de web01', 'apache2-bin'])
        ->assertMountedActionModalDontSee('openssh-server');

    foreach (['kernel' => 'kernel', 'mysql' => 'mysql_version', 'docker' => 'docker_version', 'openssh' => 'ssh_version', 'php' => 'php', 'firewall' => 'firewall_engines'] as $component => $entry) {
        Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
            ->mountAction(TestAction::make("history_{$component}")->schemaComponent($entry, 'infolist'))
            ->assertActionMounted(TestAction::make("history_{$component}")->schemaComponent($entry, 'infolist'));
    }
});

it('opens the history of a component from its column in the server list', function () {
    $this->actingAs(plainUser(), 'web');
    $server = componentFleet();

    Livewire::test(PackageHistoryTable::class, ['serverId' => $server->id, 'component' => 'php'])
        ->assertCanSeeTableRecords(PackageChange::whereIn('package', ['php8.3-fpm', 'php-common'])->get())
        ->assertCanNotSeeTableRecords(PackageChange::whereIn('package', ['phpmyadmin', 'apache2-bin'])->get());

    foreach (['apache' => 'Apache', 'php' => 'PHP', 'openssh' => 'OpenSSH'] as $component => $label) {
        Livewire::test(ListServers::class)
            ->mountTableAction("history_{$component}", $server)
            ->assertMountedActionModalSee("Historique {$label} de web01");
    }
});

it('exports the changes of the chosen components only', function () {
    componentFleet();

    expect(collect(PackageHistory::rows(['components' => ['apache', 'openssh'], 'columns' => ['package']]))->pluck('package')->sort()->values()->all())
        ->toBe(['apache2-bin', 'openssh-server']);
});

it('shows a history icon in the Apache, PHP and OpenSSH cells of the list, and the row actions first', function () {
    $this->actingAs(plainUser(), 'web');
    $server = componentFleet();
    $server->forceFill(['apache_version' => '2.4.58', 'ssh_version' => '9.6p1'])->save();

    $component = Livewire::test(ListServers::class);
    foreach (['apache', 'php', 'ssh_version'] as $column) {
        $component->assertTableColumnExists($column, fn (\Filament\Tables\Columns\TextColumn $c) => $c->getIcon('x') === 'heroicon-m-clock');
    }
    expect($component->instance()->getTable()->getRecordActionsPosition())
        ->toBe(\Filament\Tables\Enums\RecordActionsPosition::BeforeColumns);
});
