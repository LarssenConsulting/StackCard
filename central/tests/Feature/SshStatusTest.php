<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\User;
use App\Support\SshStatus;
use Livewire\Livewire;

function sshData(array $kex, array $pubkey = ['ssh-ed25519'], array $hostKeys = [], string $version = '9.6p1'): array
{
    return [
        'version' => $version, 'build' => 'Ubuntu-3ubuntu13.5', 'openssl' => 'OpenSSL 3.0.13 30 Jan 2024',
        'config' => ['kexalgorithms' => $kex, 'pubkeyacceptedalgorithms' => $pubkey],
        'host_keys' => $hostKeys,
    ];
}

it('sees a hybrid post-quantum key exchange offered by sshd', function () {
    expect(SshStatus::summary(sshData(['mlkem768x25519-sha256', 'curve25519-sha256']))['ssh_pq_kex'])->toBeTrue()
        ->and(SshStatus::summary(sshData(['sntrup761x25519-sha512@openssh.com']))['ssh_pq_kex'])->toBeTrue()
        ->and(SshStatus::summary(sshData(['mlkem768nistp256-sha256', 'ecdh-sha2-nistp256']))['ssh_pq_kex'])->toBeTrue()
        ->and(SshStatus::summary(sshData(['curve25519-sha256', 'ecdh-sha2-nistp256']))['ssh_pq_kex'])->toBeFalse();
});

it('recognises post-quantum signatures, hybrid or not', function () {
    $keys = [
        ['path' => '/etc/ssh/ssh_host_mldsa_key', 'type' => 'ssh-mldsa44-ed25519@openssh.com', 'bits' => null, 'fingerprint' => 'SHA256:pq'],
        ['path' => '/etc/ssh/ssh_host_ed25519_key', 'type' => 'ssh-ed25519', 'bits' => 256, 'fingerprint' => 'SHA256:ed'],
    ];

    expect(SshStatus::isPqSignature('ssh-mldsa44-ed25519@openssh.com'))->toBeTrue()
        ->and(SshStatus::isPqSignature('ssh-mldsa44-ed25519-cert-v01@openssh.com'))->toBeTrue()
        ->and(SshStatus::isPqSignature('ssh-ed25519'))->toBeFalse()
        ->and(SshStatus::pqHostKeyTypes($keys))->toBe(['ssh-mldsa44-ed25519@openssh.com'])
        ->and(SshStatus::summary(sshData([], ['ssh-mldsa44-ed25519@openssh.com'], $keys))['ssh_rsa'])->toBeFalse();
});

it('sees RSA through a host key or accepted user keys', function () {
    $rsaHost = [['path' => '/etc/ssh/ssh_host_rsa_key', 'type' => 'ssh-rsa', 'bits' => 3072, 'fingerprint' => 'SHA256:x']];

    expect(SshStatus::summary(sshData([], ['ssh-ed25519'], $rsaHost))['ssh_rsa'])->toBeTrue()
        ->and(SshStatus::summary(sshData([], ['ssh-ed25519', 'rsa-sha2-512']))['ssh_rsa'])->toBeTrue()
        ->and(SshStatus::summary(sshData([], ['ssh-ed25519', 'ssh-ed25519-cert-v01@openssh.com']))['ssh_rsa'])->toBeFalse()
        ->and(SshStatus::rsaHostKeys($rsaHost))->toBe([['path' => '/etc/ssh/ssh_host_rsa_key', 'bits' => 3072]]);
});

it('keeps only a well-formed version and tells unknown from no', function () {
    expect(SshStatus::summary(sshData([], version: '10.0p2'))['ssh_version'])->toBe('10.0p2')
        ->and(SshStatus::summary(sshData([], version: '{{ lookup("pipe", "id") }}'))['ssh_version'])->toBeNull()
        ->and(SshStatus::summary(['version' => '9.6p1', 'config' => null, 'host_keys' => null]))
        ->toBe(['ssh_version' => '9.6p1', 'ssh_pq_kex' => null, 'ssh_rsa' => null])
        ->and(SshStatus::summary(null))->toBe(['ssh_version' => null, 'ssh_pq_kex' => null, 'ssh_rsa' => null])
        ->and(SshStatus::summary(['config' => ['kexalgorithms' => 'oops', 'pubkeyacceptedalgorithms' => [1, null]], 'host_keys' => 'x']))
        ->toBe(['ssh_version' => null, 'ssh_pq_kex' => false, 'ssh_rsa' => false]);
});

it('stores the summary at each inventory, keeps it when the section fails and clears it without sshd', function () {
    [$server, $token] = enrolledServer();
    $snapshot = snapshotFixture();

    $this->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();
    $server->refresh();
    expect($server->ssh_version)->toBe('9.6p1')
        ->and($server->ssh_pq_kex)->toBeTrue()
        ->and($server->ssh_rsa)->toBeTrue();

    $snapshot['sections']['ssh'] = ['collected_at' => null, 'sha256' => null, 'error' => 'timeout', 'source_errors' => [], 'data' => null];
    $this->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();
    expect($server->refresh()->ssh_version)->toBe('9.6p1');

    unset($snapshot['sections']['ssh']);
    $this->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();
    expect($server->refresh()->ssh_pq_kex)->toBeTrue();

    $snapshot['sections']['ssh'] = ['collected_at' => null, 'sha256' => null, 'error' => 'not_installed', 'source_errors' => [], 'data' => null];
    $this->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();
    $server->refresh();
    expect($server->ssh_version)->toBeNull()->and($server->ssh_pq_kex)->toBeNull()->and($server->ssh_rsa)->toBeNull();
});

it('shows OpenSSH on the server sheet and in the server list, with filters', function () {
    $this->actingAs(User::factory()->create(), 'web');
    [$modern] = enrolledServer('modern', 'm1');
    $modern->forceFill(['ssh_version' => '10.0p2', 'ssh_pq_kex' => true, 'ssh_rsa' => false])->save();
    [$old] = enrolledServer('old', 'm2');
    $old->forceFill(['ssh_version' => '8.4p1', 'ssh_pq_kex' => false, 'ssh_rsa' => true])->save();
    [$unknown] = enrolledServer('unknown', 'm3');

    Livewire::test(ViewServer::class, ['record' => $modern->getRouteKey()])
        ->assertSee('OpenSSH')
        ->assertSee('10.0p2')
        ->assertSee('KEX post-quantique · RSA non accepté');

    Livewire::test(ListServers::class)
        ->assertSee('8.4p1')
        ->assertSee('RSA accepté')
        ->filterTable('ssh_without_pq_kex')
        ->assertCanSeeTableRecords([$old])
        ->assertCanNotSeeTableRecords([$modern, $unknown]);

    Livewire::test(ListServers::class)
        ->filterTable('ssh_rsa')
        ->assertCanSeeTableRecords([$old])
        ->assertCanNotSeeTableRecords([$modern, $unknown]);
});
