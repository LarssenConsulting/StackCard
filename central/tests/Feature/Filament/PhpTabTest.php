<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\PhpRelationManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Filament\Resources\Servers\Tables\ServersTable;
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
        ->assertTableColumnStateSet('php', ['8.1.9-1'], $old)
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

function phpUpdate(Server $server, string $package, string $candidate, bool $security = false): void
{
    $server->updates()->create([
        'package' => $package, 'arch' => 'amd64', 'installed_version' => null,
        'candidate_version' => $candidate, 'security' => $security, 'origins' => [],
    ]);
}

it('shows the full package version of each branch in the server list, else the short one', function () {
    [$server] = enrolledServer();
    phpRow($server, '8.1', '2029-12-31');
    phpRow($server, '8.2', '2029-12-31');
    phpRow($server, '8.3', '2029-12-31');
    $server->phpVersions()->where('branch', '8.2')->update(['package_version' => null]);
    $server->phpVersions()->where('branch', '8.3')->update(['package_version' => null, 'php_version' => null]);

    Livewire::test(ListServers::class)
        ->assertTableColumnStateSet('php', ['8.1.9-1', '8.2.9', '8.3'], $server);
});

it('colours a branch in the list by the worst of its support and its pending upgrade', function () {
    [$server] = enrolledServer();
    phpRow($server, '8.1', '2025-12-31');
    phpRow($server, '8.2', '2029-12-31');
    phpRow($server, '8.3', '2029-12-31');
    phpRow($server, '8.4', '2029-12-31');
    phpUpdate($server, 'php8.1-common', '8.1.10-1');
    phpUpdate($server, 'php8.2-common', '8.2.10-1');
    phpUpdate($server, 'php8.3-cli', '8.3.10-1');
    phpUpdate($server, 'libapache2-mod-php8.3', '8.3.10-1', security: true);
    phpUpdate($server, 'php8.4-redis', '6.1.0-2', security: true);

    Livewire::test(ListServers::class)
        ->assertSee('mise à jour disponible : 8.3.10-1 (sécurité)')
        ->assertDontSee('6.1.0-2');

    $colors = $server->fresh()->phpVersions->sortBy('id')
        ->map(fn ($row) => ServersTable::phpColor($server->fresh(), $row))->values()->all();
    expect($colors)->toBe(['danger', 'warning', 'danger', 'success']);
});

it('shows the full PHP version and its pending update on the server sheet', function () {
    [$server] = enrolledServer();
    phpRow($server, '8.3', '2029-12-31');
    phpUpdate($server, 'php8.3-common', '8.3.10-1', security: true);

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertSee('8.3.9 (paquet 8.3.9-1)')
        ->assertSee('Mise à jour disponible : 8.3.10-1 (sécurité)');
});

it('does not offer a PHP update that is already installed', function () {
    [$server] = enrolledServer();
    phpRow($server, '8.3', '2029-12-31');
    phpUpdate($server, 'php8.3-common', '8.3.9-1', security: true);

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertSee('8.3.9 (paquet 8.3.9-1)')
        ->assertDontSee('Mise à jour disponible');
    Livewire::test(ListServers::class)->assertDontSee('mise à jour disponible');
});
