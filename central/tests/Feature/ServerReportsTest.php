<?php

use App\Actions\GenerateServerReports;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\ServerReports\Pages\ListServerReports;
use App\Filament\Resources\ServerReports\ServerReportResource;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\ReportsRelationManager;
use App\Models\Client;
use App\Models\Server;
use App\Models\ServerReport;
use App\Support\CompanySettings;
use App\Support\Reports\ReportData;
use App\Support\Reports\ReportRenderer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-30 10:00:00', 'UTC'));
});

/** A server that sent the fixture inventory (sites, PHP, a pending security update, Docker…), tied to a client. */
function reportServer(): Server
{
    [$server, $token] = enrolledServer();
    app('auth')->forgetGuards();
    test()->withToken($token)->postJson('/api/v1/inventory', snapshotFixture())->assertOk();
    app('auth')->forgetGuards();
    $client = Client::create(['name' => 'Acme Industries', 'rssi_name' => 'Jeanne Martin', 'rssi_email' => 'rssi@acme.example']);
    $server->forceFill(['client_id' => $client->id])->save();

    return $server->fresh();
}

function period(): array
{
    return [Carbon::parse('2026-12-01'), Carbon::parse('2026-12-30')];
}

it('lets admins alone manage clients, with a logo kept on the private disk', function () {
    $this->actingAs(plainUser(), 'web');
    $this->get(ClientResource::getUrl('index'))->assertForbidden();

    app('auth')->forgetGuards();
    $this->actingAs(adminUser(), 'web');
    Livewire::test(CreateClient::class)
        ->fillForm(['name' => 'Acme Industries', 'logo_path' => UploadedFile::fake()->image('acme.png', 200, 80),
            'rssi_name' => 'Jeanne Martin', 'rssi_email' => 'rssi@acme.example'])
        ->call('create')
        ->assertHasNoFormErrors();

    $client = Client::sole();
    expect($client->name)->toBe('Acme Industries')
        ->and($client->logo_path)->toStartWith('client-logos/');
    Storage::disk('local')->assertExists($client->logo_path);
});

it('refuses a logo that is not a PNG or JPEG image', function () {
    $this->actingAs(adminUser(), 'web');

    Livewire::test(CreateClient::class)
        ->fillForm(['name' => 'Acme', 'logo_path' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')])
        ->call('create')
        ->assertHasFormErrors(['logo_path']);
});

it('assigns a client to a server (admins), shows it in the list and filters on it', function () {
    $acme = Client::create(['name' => 'Acme Industries']);
    [$web] = enrolledServer('web01', 'm1');
    [$db] = enrolledServer('db01', 'm2');
    $this->actingAs(adminUser(), 'web');

    Livewire::test(EditServer::class, ['record' => $web->getRouteKey()])
        ->fillForm(['client_id' => $acme->id])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($web->fresh()->client_id)->toBe($acme->id);

    Livewire::test(ListServers::class)
        ->assertTableColumnStateSet('client.name', 'Acme Industries', $web->fresh())
        ->filterTable('client', $acme->id)
        ->assertCanSeeTableRecords([$web])
        ->assertCanNotSeeTableRecords([$db]);
});

it('keeps the servers and deletes the logo when a client is deleted', function () {
    Storage::disk('local')->put('client-logos/acme.png', 'png');
    $acme = Client::create(['name' => 'Acme', 'logo_path' => 'client-logos/acme.png']);
    [$web] = enrolledServer();
    $web->forceFill(['client_id' => $acme->id])->save();

    $acme->delete();

    expect($web->fresh()->client_id)->toBeNull();
    Storage::disk('local')->assertMissing('client-logos/acme.png');
});

it('saves the company name, details and logo in the general settings', function () {
    $this->actingAs(adminUser(), 'web');

    Livewire::test(Settings::class)
        ->fillForm(['company_name' => 'Exemple Conseil', 'company_details' => "1 rue de l'Exemple\n75000 Paris",
            'company_logo' => UploadedFile::fake()->image('logo.png', 300, 100)])
        ->call('save')
        ->assertHasNoErrors();

    expect(CompanySettings::name())->toBe('Exemple Conseil')
        ->and(CompanySettings::details())->toBe("1 rue de l'Exemple\n75000 Paris")
        ->and(CompanySettings::logoPath())->toStartWith('branding/');
});

it('computes one state per point, the overall one being the worst', function () {
    $server = reportServer();
    $checks = collect(ReportData::for($server, ...period())['checks'])->keyBy('key');

    expect($checks['inventory']['level'])->toBe('ok')
        ->and($checks['updates']['level'])->toBe('danger') // the fixture has a pending security update (libssl3t64)
        ->and(ReportData::for($server, ...period())['overall'])->toBe('danger');

    $this->travel(5)->hours();
    expect(collect(ReportData::for($server->fresh(), ...period())['checks'])->firstWhere('key', 'inventory')['level'])->toBe('danger');
});

it('writes the client report for a non-technical reader and the RSSI report with the technical detail', function () {
    CompanySettings::save('Exemple Conseil', 'contact@example.com', null);
    $server = reportServer();
    $data = ReportData::for($server, ...period());

    $client = ReportRenderer::html('client', $data);
    $rssi = ReportRenderer::html('rssi', $data);

    expect($client)->toContain('Exemple Conseil', 'Acme Industries', 'web01', 'Rapport de maintenance', 'shop.example.com')
        ->toContain('01/12/2026', '30/12/2026')
        ->not->toContain('libssl3t64'); // no package names for a manager
    expect($rssi)->toContain('Rapport de sécurité', 'Jeanne Martin', 'libssl3t64', '3.0.13-0ubuntu3.5', 'OpenSSH');
});

it('escapes text that comes from an agent', function () {
    $server = reportServer();
    $server->sites()->first()->update(['server_name' => '<script>alert(1)</script>.example.com']);

    $html = ReportRenderer::html('rssi', ReportData::for($server->fresh(), ...period()));

    expect($html)->not->toContain('<script>alert(1)</script>')->toContain('&lt;script&gt;');
});

it('generates the chosen reports as PDF files on the private disk', function () {
    $server = reportServer();
    $admin = adminUser();

    $reports = app(GenerateServerReports::class)($server, $admin, ['client', 'rssi'], ...period());

    expect($reports)->toHaveCount(2)
        ->and(ServerReport::orderBy('id')->pluck('audience')->all())->toBe(['client', 'rssi']);
    foreach ($reports as $report) {
        Storage::disk('local')->assertExists($report->path);
        expect(Storage::disk('local')->get($report->path))->toStartWith('%PDF-')
            ->and($report->size)->toBeGreaterThan(1000)
            ->and($report->user_id)->toBe($admin->id)
            ->and($report->period_from->toDateString())->toBe('2026-12-01');
    }
});

it('offers the generation to admins only, with at least one report to choose', function () {
    $server = reportServer();

    $this->actingAs(plainUser(), 'web');
    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->assertActionHidden('generateReports');

    app('auth')->forgetGuards();
    $this->actingAs(adminUser(), 'web');
    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->callAction('generateReports', ['audiences' => []])
        ->assertHasActionErrors(['audiences' => 'required']);

    Livewire::test(ViewServer::class, ['record' => $server->getRouteKey()])
        ->callAction('generateReports', ['audiences' => ['rssi'], 'period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30'])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $report = ServerReport::sole();
    expect($report->audience)->toBe('rssi')
        ->and($report->period_from->toDateString())->toBe('2026-11-01')
        ->and($report->period_to->toDateString())->toBe('2026-11-30');
});

it('lists, downloads and deletes the reports on the server sheet, for admins only', function () {
    $server = reportServer();
    [$report] = app(GenerateServerReports::class)($server, null, ['client'], ...period());

    $this->actingAs(plainUser(), 'web');
    expect(ReportsRelationManager::canViewForRecord($server, ViewServer::class))->toBeFalse();

    app('auth')->forgetGuards();
    $this->actingAs(adminUser(), 'web');
    expect(ReportsRelationManager::canViewForRecord($server, ViewServer::class))->toBeTrue();
    Livewire::test(ReportsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->assertCanSeeTableRecords([$report])
        ->callTableAction('download', $report)
        ->assertFileDownloaded('rapport-client-'.$server->slug.'-2026-12-30.pdf');

    Livewire::test(ReportsRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->callTableAction('delete', $report);
    expect(ServerReport::count())->toBe(0);
    Storage::disk('local')->assertMissing($report->path);
});

it('deletes the report files with their server', function () {
    $server = reportServer();
    [$report] = app(GenerateServerReports::class)($server, null, ['rssi'], ...period());

    $server->delete();

    Storage::disk('local')->assertMissing($report->path);
});

it('lists every report on its own page, for admins only', function () {
    $this->actingAs(plainUser(), 'web');
    $this->get(ServerReportResource::getUrl('index'))->assertForbidden();

    $server = reportServer();
    [$report] = app(GenerateServerReports::class)($server, null, ['client'], ...period());
    app('auth')->forgetGuards();
    $this->actingAs(adminUser(), 'web');
    Livewire::test(ListServerReports::class)
        ->assertCanSeeTableRecords([$report]);
});

it('flags expired and soon-expiring certificates in the summary, and merges the vhosts of one site', function () {
    $server = reportServer();
    $server->sites()->create(['server_name' => 'shop.example.com', 'port' => 443, 'https' => true,
        'cert_expires_at' => now()->addYear(), 'type' => 'php-fpm', 'aliases' => [], 'technologies' => []]);
    $data = ReportData::for($server->fresh(), ...period());

    $check = collect($data['checks'])->firstWhere('key', 'certificates');
    expect($check['level'])->toBe('danger')
        ->and($check['text'])->toContain('api.example.com');
    $shop = collect($data['sites'])->firstWhere('name', 'shop.example.com');
    expect($shop['https'])->toBeTrue()
        ->and(collect($data['sites'])->where('name', 'shop.example.com'))->toHaveCount(1);
});

it('lets admins alone delete a server, which takes its reports with it', function () {
    $server = reportServer();
    app(GenerateServerReports::class)($server, null, ['client'], ...period());

    $this->actingAs(plainUser(), 'web');
    Livewire::test(EditServer::class, ['record' => $server->getRouteKey()])->assertActionHidden('delete');
    expect(auth()->user()->can('delete', $server))->toBeFalse()
        ->and(auth()->user()->can('update', $server))->toBeTrue()
        ->and(auth()->user()->can('viewAny', Server::class))->toBeTrue();

    app('auth')->forgetGuards();
    $this->actingAs(adminUser(), 'web');
    Livewire::test(EditServer::class, ['record' => $server->getRouteKey()])->callAction('delete');
    expect(Server::find($server->id))->toBeNull()->and(ServerReport::count())->toBe(0);
});
