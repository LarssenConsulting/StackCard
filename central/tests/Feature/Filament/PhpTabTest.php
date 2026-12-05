<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\PhpRelationManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-05 12:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(), 'web');
});

function phpRow(Server $server, string $branch, ?string $until, array $sapis = [], string $origin = 'ppa'): void
{
    $server->phpVersions()->create([
        'branch' => $branch, 'php_version' => "{$branch}.9", 'package_version' => "{$branch}.9-1",
        'sapis' => $sapis, 'origin' => $origin, 'origin_detail' => null,
        'support_basis' => $origin === 'ubuntu' ? 'ubuntu' : 'php', 'supported_until' => $until,
    ]);
}

it('is a tab of the server sheet', function () {
    expect(ServerResource::getRelations())->toContain(PhpRelationManager::class);
});

it('shows each branch with its types, provenance and end of support', function () {
    [$server] = enrolledServer();
    phpRow($server, '8.1', '2025-12-31', [
        ['sapi' => 'fpm', 'package' => 'php8.1-fpm', 'version' => '8.1.9-1', 'active' => true],
        ['sapi' => 'apache2', 'package' => 'libapache2-mod-php8.1', 'version' => '8.1.9-1', 'active' => false],
        ['sapi' => 'cgi', 'package' => 'php8.1-cgi', 'version' => '8.1.9-1', 'active' => null],
    ]);
    phpRow($server, '8.3', '2029-04-30', origin: 'ubuntu');

    Livewire::test(PhpRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->assertOk()
        ->assertSee('8.1.9')
        ->assertSee('fpm (actif)')
        ->assertSee('apache2 (inactif)')
        ->assertSee('cgi')
        ->assertSee('PPA (sury.org)')
        ->assertSee('obsolète')
        ->assertSee('php.net')
        ->assertSee('supportée')
        ->assertSee('support Ubuntu');
});

it('shows the branches in the server list and filters the obsolete and ending ones', function () {
    [$old] = enrolledServer('old', 'm1');
    phpRow($old, '8.1', '2025-12-31');
    [$soon] = enrolledServer('soon', 'm2');
    phpRow($soon, '8.2', '2026-12-31');
    [$fine] = enrolledServer('fine', 'm3');
    phpRow($fine, '8.3', '2029-04-30', origin: 'ubuntu');
    [$none] = enrolledServer('none', 'm4');

    Livewire::test(ListServers::class)
        ->assertCanSeeTableRecords([$old, $soon, $fine, $none])
        ->assertTableColumnStateSet('php', ['8.1'], $old)
        ->filterTable('php_eol')
        ->assertCanSeeTableRecords([$old])
        ->assertCanNotSeeTableRecords([$soon, $fine, $none]);

    Livewire::test(ListServers::class)
        ->filterTable('php_ending')
        ->assertCanSeeTableRecords([$soon])
        ->assertCanNotSeeTableRecords([$old, $fine, $none]);
});

it('sums the branches up on the sheet', function () {
    [$server] = enrolledServer();
    phpRow($server, '8.1', '2025-12-31');

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertOk()
        ->assertSee('Une branche n’est plus corrigée');
});
