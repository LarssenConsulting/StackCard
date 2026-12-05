<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\UpdatesRelationManager;
use App\Filament\Resources\Servers\Tables\ServersTable;
use App\Models\Server;
use Livewire\Livewire;

/*
 * Upgrades held back by Ubuntu's phased rollout (`apt_updates.data.phased`, agent 0.9): APT installs them
 * later by itself, so they are not pending, but StackCard shows them apart instead of letting them vanish.
 */

/** Post the fixture for an enrolled server, with `apt_updates` rewritten by $change (cache one hour old). */
function ingestPhased($test, string $token, ?callable $change = null): void
{
    app('auth')->forgetGuards();
    $test->withToken($token)->postJson('/api/v1/inventory', snapshotFixture(function (array $s) use ($change) {
        $s['sections']['apt_updates']['data']['cache_updated_at'] = now()->subHour()->toIso8601ZuluString();

        return $change ? $change($s) : $s;
    }))->assertOk();
}

it('counts phased upgrades apart, never as pending', function () {
    [$server, $token] = enrolledServer();
    ingestPhased($this, $token);

    $server = $server->fresh();
    expect($server->phased_updates_count)->toBe(1)
        ->and($server->updates_count)->toBe(2)
        ->and($server->updates()->pluck('package')->all())->not->toContain('libdrm2')
        ->and($server->updatesState())->toBe('ok');
});

it('leaves the phased count unknown for an agent that does not report it, or could not read it', function () {
    [$server, $token] = enrolledServer();
    ingestPhased($this, $token, function (array $s) {
        unset($s['sections']['apt_updates']['data']['phased']);

        return $s;
    });
    expect($server->fresh()->phased_updates_count)->toBeNull();

    ingestPhased($this, $token, function (array $s) {
        $s['sections']['apt_updates']['data']['phased'] = null;
        $s['sections']['apt_updates']['source_errors'] = ['phased' => 'apt-get exited 100'];

        return $s;
    });
    expect($server->fresh()->phased_updates_count)->toBeNull();
});

it('skips malformed phased entries and counts an empty list as zero', function () {
    [$server, $token] = enrolledServer();
    ingestPhased($this, $token, function (array $s) {
        $s['sections']['apt_updates']['data']['phased'] = [
            ['package' => 'libdrm2', 'arch' => 'amd64', 'candidate' => '2.4.122'],
            ['package' => '', 'candidate' => '1'], 'garbage', ['candidate' => '1'],
        ];

        return $s;
    });
    expect($server->fresh()->phased_updates_count)->toBe(1);

    ingestPhased($this, $token, function (array $s) {
        $s['sections']['apt_updates']['data']['phased'] = [];

        return $s;
    });
    expect($server->fresh()->phased_updates_count)->toBe(0);
});

it('adds the phased upgrades to the server list label and tooltip, without changing the colour', function () {
    $server = Server::create(['name' => 'web01', 'slug' => 'web01', 'status' => Server::STATUS_ACTIVE]);
    $server->forceFill(['updates_received_at' => now(), 'apt_cache_updated_at' => now()->subHour(),
        'updates_count' => 0, 'security_updates_count' => 0, 'phased_updates_count' => 4])->save();
    $one = Server::create(['name' => 'web02', 'slug' => 'web02', 'status' => Server::STATUS_ACTIVE]);
    $one->forceFill(['updates_received_at' => now(), 'apt_cache_updated_at' => now()->subHour(),
        'updates_count' => 9, 'security_updates_count' => 5, 'phased_updates_count' => 1])->save();

    expect(ServersTable::updatesLabel($server))->toBe('à jour + 4 progressives')
        ->and(ServersTable::updatesColor($server))->toBe('success')
        ->and(ServersTable::updatesTooltip($server))->toContain('4 mises à jour en diffusion progressive Ubuntu : APT les installera plus tard')
        ->and(ServersTable::updatesLabel($one))->toBe('9 dont 5 sécu + 1 progressive')
        ->and(ServersTable::updatesTooltip($one))->toContain('1 mise à jour en diffusion progressive Ubuntu : APT l’installera plus tard');

    $this->actingAs(plainUser(), 'web');
    Livewire::test(ListServers::class)->assertTableColumnStateSet('updates', 'à jour + 4 progressives', $server);
});

it('shows nothing about phased upgrades when there are none or they are unknown', function () {
    $server = Server::create(['name' => 'web01', 'slug' => 'web01', 'status' => Server::STATUS_ACTIVE]);
    $server->forceFill(['updates_received_at' => now(), 'apt_cache_updated_at' => now()->subHour(),
        'updates_count' => 0, 'security_updates_count' => 0, 'phased_updates_count' => 0])->save();

    expect(ServersTable::updatesLabel($server))->toBe('à jour')
        ->and(ServersTable::updatesTooltip($server))->not->toContain('progressive');

    $server->forceFill(['phased_updates_count' => null])->save();
    expect(ServersTable::updatesLabel($server))->toBe('à jour');
});

it('lists the phased upgrades in the server tab header', function () {
    [$server, $token] = enrolledServer();
    ingestPhased($this, $token);
    $this->actingAs(plainUser(), 'web');

    expect(UpdatesRelationManager::summaryData($server->fresh())['phased'])->toBe(['libdrm2 2.4.122-1~ubuntu0.24.04.1']);
    Livewire::test(UpdatesRelationManager::class, ['ownerRecord' => $server->fresh(), 'pageClass' => ViewServer::class])
        ->assertSeeText('Diffusion progressive')
        ->assertSeeText('libdrm2 2.4.122-1~ubuntu0.24.04.1')
        ->assertSeeText('APT les installera plus tard');

    ingestPhased($this, $token, function (array $s) {
        unset($s['sections']['apt_updates']['data']['phased']);
        $s['sections']['apt_updates']['sha256'] = str_repeat('a', 64);  // new data, new section row

        return $s;
    });
    expect(UpdatesRelationManager::summaryData($server->fresh())['phased'])->toBeNull();
    Livewire::test(UpdatesRelationManager::class, ['ownerRecord' => $server->fresh(), 'pageClass' => ViewServer::class])
        ->assertSeeText('non relevée (agent < 0.9)');
});

it('exposes the phased upgrades through the read API, field by field', function () {
    [, $readToken] = readClient();
    [$server, $token] = enrolledServer('web01', 'm1');
    ingestPhased($this, $token, function (array $s) {
        $s['sections']['apt_updates']['data']['phased'][0]['extra'] = 'never sent';

        return $s;
    });
    [$bare] = enrolledServer('bare01', 'm2');

    $servers = collect(readApi($this, $readToken, 'servers')->assertOk()->json('data'))->keyBy('name');
    expect($servers['web01']['phased_updates'])->toBe(1)
        ->and($servers['bare01']['phased_updates'])->toBeNull();

    readApi($this, $readToken, "servers/{$server->slug}/updates")->assertOk()
        ->assertJsonPath('data.phased', [[
            'package' => 'libdrm2', 'arch' => 'amd64', 'installed_version' => '2.4.120-2build1',
            'candidate_version' => '2.4.122-1~ubuntu0.24.04.1', 'security' => false, 'origins' => ['noble-updates'],
        ]]);
    readApi($this, $readToken, "servers/{$bare->slug}/updates")->assertOk()->assertJsonPath('data.phased', null);
});

it('gives Ansible the phased count as a hostvar but keeps the server out of updates_pending', function () {
    [, $readToken] = readClient();
    $server = Server::create(['name' => 'web01', 'slug' => 'web01', 'status' => Server::STATUS_ACTIVE, 'primary_ip' => '192.0.2.10']);
    $server->forceFill(['approved_ip' => '192.0.2.10', 'updates_received_at' => now(), 'apt_cache_updated_at' => now()->subHour(),
        'updates_count' => 0, 'security_updates_count' => 0, 'phased_updates_count' => 4])->save();

    $response = readApi($this, $readToken, 'inventory/ansible')->assertOk()
        ->assertJsonPath('_meta.hostvars.web01.stackcard_phased_updates', 4);
    expect($response->json())->not->toHaveKey('updates_pending');
});
