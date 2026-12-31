@extends('reports.layout')

@section('title', 'Rapport de sécurité')

@section('meta')
    @if ($client && $client['rssi_name'])<tr><td class="k">Destinataire</td><td>{{ $client['rssi_name'] }}{{ $client['rssi_email'] ? ' · '.$client['rssi_email'] : '' }}</td></tr>@endif
@endsection

@section('overall_text')
    @switch($overall)
        @case('ok') Aucun point de sécurité en défaut au moment de la génération. @break
        @case('warning') Points à traiter sans urgence : voir la synthèse et le détail ci-dessous. @break
        @default Au moins un point de sécurité est en défaut et demande une action rapide.
    @endswitch
@endsection

@section('content')
    <h2>Système</h2>
    <table class="grid">
        <tr><td style="width:45mm" class="muted">Système</td><td>{{ $server['os'] ?? '—' }}</td></tr>
        <tr><td class="muted">Noyau</td><td class="mono">{{ $server['kernel'] ?? '—' }}</td></tr>
        <tr><td class="muted">Virtualisation</td><td>{{ $server['virtualization'] ?? '—' }}</td></tr>
        <tr><td class="muted">Redémarrage requis</td><td>{{ $server['reboot_required'] ? 'Oui' : 'Non' }}</td></tr>
        <tr><td class="muted">Apache</td><td class="mono">{{ $server['apache'] ?? '—' }}</td></tr>
        <tr><td class="muted">Inventaire</td><td>agent StackCard {{ $server['agent'] ?? '?' }}, dernier envoi le {{ $server['last_seen'] ?? '—' }}</td></tr>
    </table>

    <h2>Mises à jour en attente ({{ count($updates) }})</h2>
    @if (empty($updates))
        <p>Aucune mise à jour en attente{{ $updates_state === 'ok' ? '.' : ' connue (état : '.$updates_state.').' }}</p>
    @else
        <table class="grid">
            <tr><th>Paquet</th><th>Installé</th><th>Disponible</th><th>Sécurité</th></tr>
            @foreach ($updates as $u)
                <tr><td class="mono">{{ $u['package'] }}</td><td class="mono">{{ $u['installed'] ?? '(nouveau)' }}</td><td class="mono">{{ $u['candidate'] }}</td>
                    <td>@if ($u['security'])<span class="badge danger">sécurité</span>@endif</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Paquets changés sur la période ({{ count($changes) }})</h2>
    @if (empty($changes))
        <p class="muted">Aucun changement de paquet du {{ $period['from'] }} au {{ $period['to'] }}.</p>
    @else
        <table class="grid">
            <tr><th>Date</th><th>Paquet</th><th>Changement</th><th>Avant → après</th><th></th></tr>
            @foreach ($changes as $c)
                <tr><td class="small">{{ $c['date'] }}</td><td class="mono">{{ $c['package'] }}</td><td class="small">{{ $c['change'] }}</td>
                    <td class="mono">{{ $c['from'] ?? '—' }} → {{ $c['to'] ?? '—' }}</td>
                    <td>@if ($c['security'])<span class="badge danger">sécurité</span>@endif</td></tr>
            @endforeach
        </table>
    @endif

    @if (! empty($php))
        <h2>PHP</h2>
        <table class="grid">
            <tr><th>Branche</th><th>Version</th><th>Paquet</th><th>Provenance</th><th>Support</th></tr>
            @foreach ($php as $row)
                <tr><td>{{ $row['branch'] }}</td><td class="mono">{{ $row['version'] ?? '—' }}</td><td class="mono">{{ $row['package'] ?? '—' }}</td>
                    <td class="small">{{ $row['origin'] }}</td><td><span class="dot {{ $row['level'] }}"></span>{{ $row['status'] }}{{ $row['until'] ? ' ('.$row['until'].')' : '' }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>OpenSSH</h2>
    <table class="grid">
        <tr><td style="width:45mm" class="muted">Version</td><td class="mono">{{ $ssh['version'] ?? '—' }}</td></tr>
        <tr><td class="muted">Échange de clés post-quantique</td><td>{{ $ssh['pq'] === null ? 'inconnu' : ($ssh['pq'] ? 'proposé (mlkem / sntrup)' : 'non proposé') }}</td></tr>
        <tr><td class="muted">RSA</td><td>{{ $ssh['rsa'] === null ? 'inconnu' : ($ssh['rsa'] ? 'clé d’hôte RSA ou clés utilisateur RSA acceptées' : 'non utilisé') }}</td></tr>
    </table>

    <h2>Pare-feu et exposition</h2>
    <table class="grid">
        <tr><td style="width:45mm" class="muted">Filtrage du trafic entrant</td><td>{{ $firewall['label'] }}</td></tr>
        @if ($firewall['ufw'])<tr><td class="muted">UFW</td><td>{{ $firewall['ufw']['status'] }} · entrant {{ $firewall['ufw']['incoming'] ?? '?' }} · sortant {{ $firewall['ufw']['outgoing'] ?? '?' }}</td></tr>@endif
    </table>
    @if (! empty($exposed))
        <h3>Services publiés sur le réseau, hors Apache</h3>
        <table class="grid">
            <tr><th>Type</th><th>Nom</th><th>Adresses</th></tr>
            @foreach ($exposed as $e)
                <tr><td class="small">{{ $e['kind'] }}</td><td>{{ $e['name'] }}</td><td class="mono">{{ implode(', ', $e['sockets']) }}</td></tr>
            @endforeach
        </table>
    @endif

    @if (! empty($containers))
        <h2>Conteneurs Docker</h2>
        <table class="grid">
            <tr><th>Conteneur</th><th>Image</th><th>État</th><th>En cours</th><th>Disponible</th></tr>
            @foreach ($containers as $c)
                <tr><td>{{ $c['name'] }}</td><td class="mono">{{ $c['image'] }}</td><td class="small">{{ $c['state'] }}</td>
                    <td class="mono">{{ $c['running'] ?? '—' }}</td><td>@if ($c['level'])<span class="dot {{ $c['level'] }}"></span>@endif{{ $c['available'] }}</td></tr>
            @endforeach
        </table>
    @endif

    @if (! empty($sites))
        <h2>Sites et certificats</h2>
        <table class="grid">
            <tr><th>Site</th><th>Type</th><th>HTTPS</th><th>Certificat jusqu’au</th></tr>
            @foreach ($sites as $site)
                <tr><td>{{ $site['name'] }}</td><td class="small">{{ $site['type'] }}</td><td>{{ $site['https'] ? 'oui' : 'non' }}</td>
                    <td>@if ($site['cert_expires'])<span class="dot {{ $site['cert_level'] }}"></span>{{ $site['cert_expires'] }}@else —@endif</td></tr>
            @endforeach
        </table>
    @endif

    @if ($review)
        <h2>Configuration Apache (analyse du {{ $review['date'] }})</h2>
        <p>{{ $review['summary'] }}</p>
        @if (! empty($review['findings']))
            <table class="grid">
                <tr><th>Gravité</th><th>Constat</th><th>Correction</th></tr>
                @foreach ($review['findings'] as $f)
                    <tr><td class="small">{{ $f['severity'] }}</td>
                        <td><strong>{{ $f['title'] }}</strong><div class="small muted mono">{{ $f['file'] }}{{ $f['line'] ? ':'.$f['line'] : '' }}</div></td>
                        <td class="small">{{ $f['recommendation'] }}</td></tr>
                @endforeach
            </table>
            @if ($review['total'] > count($review['findings']))<p class="small muted">{{ $review['total'] - count($review['findings']) }} autre(s) constat(s) dans StackCard.</p>@endif
        @endif
    @endif
@endsection
