<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use Livewire\Livewire;

/** IPv6 chosen by the kernel to go out (agent 0.10), next to the IPv4 in the server list. */
function postInventory($test, string $token, array $snapshot)
{
    return $test->withToken($token)->postJson('/api/v1/inventory', $snapshot);
}

it('stores the primary IPv6 an agent 0.10 reports, and nothing for an older agent', function () {
    [$server, $token] = enrolledServer();
    $snapshot = snapshotFixture();

    postInventory($this, $token, $snapshot)->assertOk();
    expect($server->refresh()->primary_ipv6)->toBe('2001:db8::11');

    unset($snapshot['server']['primary_ipv6']);
    postInventory($this, $token, $snapshot)->assertOk();
    expect($server->refresh()->primary_ipv6)->toBeNull();
});

it('refuses a primary IPv6 that is not an IPv6 address', function (string $value) {
    [, $token] = enrolledServer();
    $snapshot = snapshotFixture();
    $snapshot['server']['primary_ipv6'] = $value;

    postInventory($this, $token, $snapshot)->assertUnprocessable();
})->with(['10.0.0.11', 'fe80::1%eth0', '{{ lookup }}', 'not-an-ip']);

it('gives the primary IPv6 in the read API and on the server sheet', function () {
    [$server] = enrolledServer();
    $server->forceFill(['primary_ip' => '10.0.0.11', 'primary_ipv6' => '2001:db8::11'])->save();
    [, $readToken] = readClient();

    readApi($this, $readToken, "servers/{$server->slug}")->assertJsonPath('data.primary_ipv6', '2001:db8::11');

    $this->actingAs(plainUser(), 'web');
    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertSee('IPv6 principale')
        ->assertSee('2001:db8::11');
});

it('shows both addresses in the list and finds a server by its IPv6', function () {
    $dual = Server::create(['name' => 'dual', 'primary_ip' => '10.0.0.11', 'primary_ipv6' => '2001:db8::11']);
    $v4 = Server::create(['name' => 'v4only', 'primary_ip' => '10.0.0.12']);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)
        ->assertTableColumnStateSet('primary_ip', ['10.0.0.11', '2001:db8::11'], $dual)
        ->assertTableColumnStateSet('primary_ip', ['10.0.0.12'], $v4)
        ->searchTable('2001:db8::11')
        ->assertCanSeeTableRecords([$dual])
        ->assertCanNotSeeTableRecords([$v4]);
});

it('sorts the agent versions as numbers', function () {
    $old = Server::create(['name' => 'old', 'agent_version' => '0.9.1']);
    $new = Server::create(['name' => 'new', 'agent_version' => '0.10.0']);
    $oldest = Server::create(['name' => 'oldest', 'agent_version' => '0.5.0']);
    $this->actingAs(plainUser(), 'web');

    Livewire::test(ListServers::class)
        ->sortTable('agent_version')
        ->assertCanSeeTableRecords([$oldest, $old, $new], inOrder: true);
});
