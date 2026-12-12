<?php

use App\Filament\Resources\Servers\Pages\ViewServer;
use Livewire\Livewire;

/** The fixture's packages section with apache2 replaced (or removed when $row is null). */
function withApachePackage(array $snapshot, ?array $row): array
{
    $packages = array_values(array_filter($snapshot['sections']['packages']['data'], fn ($p) => $p['package'] !== 'apache2'));
    if ($row !== null) {
        $packages[] = array_merge(['package' => 'apache2', 'arch' => 'amd64', 'source_package' => 'apache2', 'installed_at' => null], $row);
    }
    $snapshot['sections']['packages']['data'] = $packages;
    $snapshot['sections']['packages']['sha256'] = hash('sha256', json_encode($packages));

    return $snapshot;
}

function sectionState(string $error): array
{
    return ['collected_at' => null, 'sha256' => null, 'error' => $error, 'source_errors' => [], 'data' => null];
}

it('stores the apache2 package version, keeps it when the section fails or is not due, clears it when apache2 is gone', function () {
    [$server, $token] = enrolledServer();
    $snapshot = snapshotFixture();
    $post = fn (array $body) => $this->withToken($token)->postJson('/api/v1/inventory', $body)->assertOk();

    $post($snapshot);
    expect($server->refresh()->apache_package_version)->toBe('2.4.58-1ubuntu8.5');

    $failed = $snapshot;
    $failed['sections']['packages'] = sectionState('timeout');
    $post($failed);
    expect($server->refresh()->apache_package_version)->toBe('2.4.58-1ubuntu8.5');

    $notDue = $snapshot;
    $notDue['sections']['packages'] = sectionState('skipped_not_due');
    $post($notDue);
    expect($server->refresh()->apache_package_version)->toBe('2.4.58-1ubuntu8.5');

    $post(withApachePackage($snapshot, ['version' => '2.4.58-1ubuntu8.5', 'source_version' => '2.4.58-1ubuntu8.5', 'status' => 'rc']));
    expect($server->refresh()->apache_package_version)->toBeNull();

    $post(withApachePackage($snapshot, ['version' => '2.4.58-1ubuntu8.6', 'source_version' => '2.4.58-1ubuntu8.6', 'status' => 'ii']));
    expect($server->refresh()->apache_package_version)->toBe('2.4.58-1ubuntu8.6');

    $post(withApachePackage($snapshot, null));
    expect($server->refresh()->apache_package_version)->toBeNull();
});

it('drops a version that does not look like a Debian version', function () {
    [$server, $token] = enrolledServer();
    $snapshot = withApachePackage(snapshotFixture(), ['version' => '{{ x }}', 'source_version' => '{{ x }}', 'status' => 'ii']);

    $this->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();

    expect($server->refresh()->apache_package_version)->toBeNull();
});

it('gives the apache2 package version in the read API', function () {
    [$server] = enrolledServer();
    $server->forceFill(['apache_package_version' => '2.4.58-1ubuntu8.5'])->save();
    [, $readToken] = readClient();

    readApi($this, $readToken, 'servers')->assertJsonPath('data.0.apache_package_version', '2.4.58-1ubuntu8.5');
    app('auth')->forgetGuards();
    readApi($this, $readToken, "servers/{$server->slug}")->assertJsonPath('data.apache_package_version', '2.4.58-1ubuntu8.5');
});

it('shows the full Apache version and its pending update on the server sheet', function () {
    $this->actingAs(adminUser(), 'web');
    [$server] = enrolledServer();
    $server->forceFill(['apache_version' => '2.4.58', 'apache_package_version' => '2.4.58-1ubuntu8.5'])->save();
    $server->updates()->create([
        'package' => 'apache2', 'arch' => 'amd64', 'installed_version' => '2.4.58-1ubuntu8.5',
        'candidate_version' => '2.4.58-1ubuntu8.6', 'security' => true, 'origins' => [],
    ]);

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertSee('2.4.58 (paquet 2.4.58-1ubuntu8.5)')
        ->assertSee('Mise à jour disponible : 2.4.58-1ubuntu8.6 (sécurité)');
});

it('shows the short Apache version alone when the package is unknown', function () {
    $this->actingAs(adminUser(), 'web');
    [$server] = enrolledServer();
    $server->forceFill(['apache_version' => '2.4.58'])->save();

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertSee('2.4.58')
        ->assertDontSee('(paquet')
        ->assertDontSee('Mise à jour disponible');
});

it('keeps the version of a held apache2 package', function () {
    [$server, $token] = enrolledServer();
    $snapshot = withApachePackage(snapshotFixture(), ['version' => '2.4.58-1ubuntu8.5', 'source_version' => '2.4.58-1ubuntu8.5', 'status' => 'hi']);

    $this->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();

    expect($server->refresh()->apache_package_version)->toBe('2.4.58-1ubuntu8.5');
});

it('shows the package version even when apache2 -v gave nothing', function () {
    $this->actingAs(adminUser(), 'web');
    [$server] = enrolledServer();
    $server->forceFill(['apache_version' => null, 'apache_package_version' => '2.4.58-1ubuntu8.5'])->save();

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])->assertSee('paquet 2.4.58-1ubuntu8.5');
});

it('does not offer an Apache update that is already installed', function () {
    $this->actingAs(adminUser(), 'web');
    [$server] = enrolledServer();
    $server->forceFill(['apache_version' => '2.4.58', 'apache_package_version' => '2.4.58-1ubuntu8.6'])->save();
    $server->updates()->create([
        'package' => 'apache2', 'arch' => 'amd64', 'installed_version' => '2.4.58-1ubuntu8.5',
        'candidate_version' => '2.4.58-1ubuntu8.6', 'security' => true, 'origins' => [],
    ]);

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertSee('2.4.58 (paquet 2.4.58-1ubuntu8.6)')
        ->assertDontSee('Mise à jour disponible');
});

it('shows Apache in the server list, coloured by its pending upgrade', function () {
    $this->actingAs(plainUser(), 'web');
    [$current] = enrolledServer('current', 'm1');
    $current->forceFill(['apache_version' => 'Apache/2.4.66 (Ubuntu)', 'apache_package_version' => '2.4.66-2ubuntu1'])->save();
    [$behind] = enrolledServer('behind', 'm2');
    $behind->forceFill(['apache_version' => 'Apache/2.4.58 (Ubuntu)', 'apache_package_version' => '2.4.58-1ubuntu8.5'])->save();
    $behind->updates()->create([
        'package' => 'apache2', 'arch' => 'amd64', 'installed_version' => '2.4.58-1ubuntu8.5',
        'candidate_version' => '2.4.58-1ubuntu8.6', 'security' => true, 'origins' => [],
    ]);
    [$short] = enrolledServer('short', 'm3');
    $short->forceFill(['apache_version' => 'Apache/2.4.52 (Ubuntu)'])->save();

    Livewire::test(\App\Filament\Resources\Servers\Pages\ListServers::class)
        ->assertTableColumnStateSet('apache', '2.4.66-2ubuntu1', $current)
        ->assertTableColumnStateSet('apache', '2.4.58-1ubuntu8.5', $behind)
        ->assertTableColumnStateSet('apache', 'Apache/2.4.52 (Ubuntu)', $short)
        ->assertSee('Mise à jour disponible : 2.4.58-1ubuntu8.6 (sécurité)');

    $column = fn ($record) => \App\Filament\Resources\Servers\Tables\ServersTable::apacheColor($record);
    expect($column($current->fresh()))->toBeNull()
        ->and($column($behind->fresh()))->toBe('danger');
});
