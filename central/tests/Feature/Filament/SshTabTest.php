<?php

use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\SshRelationManager;
use App\Filament\Resources\Servers\ServerResource;
use App\Models\Server;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    [$this->server] = enrolledServer();
    $this->actingAs(User::factory()->create(), 'web');
});

function sshSection(Server $server, string $name, ?array $data, ?string $error = null, array $sourceErrors = []): void
{
    $server->sections()->create([
        'section' => $name, 'collected_at' => now(), 'sha256' => $data === null ? null : str_repeat('a', 64),
        'error' => $error, 'source_errors' => $sourceErrors, 'data' => $data,
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
}

function sshTab(Server $server)
{
    return Livewire::test(SshRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class]);
}

it('is a tab of the server sheet', function () {
    expect(ServerResource::getRelations())->toContain(SshRelationManager::class);
});

it('shows the version, the key exchange, RSA use and the host keys', function () {
    sshSection($this->server, 'ssh', [
        'version' => '9.6p1', 'build' => 'Ubuntu-3ubuntu13.5', 'openssl' => 'OpenSSL 3.0.13 30 Jan 2024',
        'config' => [
            'kexalgorithms' => ['sntrup761x25519-sha512@openssh.com', 'curve25519-sha256'],
            'pubkeyacceptedalgorithms' => ['ssh-ed25519', 'rsa-sha2-512'],
            'permitrootlogin' => ['prohibit-password'], 'passwordauthentication' => ['no'],
        ],
        'host_keys' => [
            ['path' => '/etc/ssh/ssh_host_ed25519_key', 'type' => 'ssh-ed25519', 'bits' => 256, 'fingerprint' => 'SHA256:ed'],
            ['path' => '/etc/ssh/ssh_host_rsa_key', 'type' => 'ssh-rsa', 'bits' => 2048, 'fingerprint' => 'SHA256:rsa'],
            ['path' => '/etc/ssh/ssh_host_mldsa_key', 'type' => 'ssh-mldsa44-ed25519@openssh.com', 'bits' => null, 'fingerprint' => 'SHA256:pq'],
            'not a row',
            ['path' => '/etc/ssh/broken'],
        ],
    ]);
    sshSection($this->server, 'persistence', ['authorized_keys' => [
        ['user' => 'root', 'type' => 'ssh-rsa', 'fingerprint' => 'SHA256:a'],
        ['user' => 'deploy', 'type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:b'],
    ]]);

    sshTab($this->server)
        ->assertSuccessful()
        ->assertSee('9.6p1')
        ->assertSee('OpenSSL 3.0.13 30 Jan 2024')
        ->assertSee('KEX post-quantique')
        ->assertSee('sntrup761x25519-sha512@openssh.com')
        ->assertSee('2048 bits')
        ->assertSee('1 clé(s) RSA dans les authorized_keys', false)
        ->assertSee('prohibit-password')
        ->assertSee('SHA256:rsa')
        ->assertSee('ssh-mldsa44-ed25519@openssh.com')
        ->assertDontSee('/etc/ssh/broken');

    expect(SshRelationManager::summaryData($this->server))
        ->rsaUserAccepted->toBeTrue()
        ->rsaAuthorizedKeys->toBe(1)
        ->pqOffered->toBe(['sntrup761x25519-sha512@openssh.com'])
        ->pqHostKeys->toBe(['ssh-mldsa44-ed25519@openssh.com'])
        ->and(SshRelationManager::hostKeyRows($this->server))->toHaveCount(3);
});

it('says when the agent has not reported SSH yet', function () {
    sshTab($this->server)->assertSuccessful()->assertSee('Pas encore remonté par l’agent', false);
    expect(SshRelationManager::summaryData($this->server)['version'])->toBeNull();
});

it('says when the server has no sshd', function () {
    sshSection($this->server, 'ssh', null, 'not_installed');

    sshTab($this->server)->assertSuccessful()->assertSee('Pas de serveur OpenSSH', false);
});

it('shows why the configuration could not be read', function () {
    sshSection($this->server, 'ssh', ['version' => '9.6p1', 'build' => null, 'openssl' => null, 'config' => null, 'host_keys' => null],
        sourceErrors: ['config' => 'sshd -T exited 255: Bad configuration option: Foo']);

    sshTab($this->server)
        ->assertSuccessful()
        ->assertSee('Configuration de sshd non lue', false)
        ->assertSee('Bad configuration option: Foo');
});

it('escapes agent text', function () {
    sshSection($this->server, 'ssh', [
        'version' => '9.6p1', 'build' => '<script>x</script>', 'openssl' => null,
        'config' => ['kexalgorithms' => ['<b>kex</b>']], 'host_keys' => [],
    ]);

    sshTab($this->server)->assertSuccessful()->assertDontSee('<script>x</script>', false)->assertDontSee('<b>kex</b>', false);
});
