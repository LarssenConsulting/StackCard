@extends('reports.layout')

@section('title', 'Rapport de maintenance')

@section('overall_text')
    @switch($overall)
        @case('ok') Le serveur est à jour et correctement protégé. Aucune action n’est nécessaire. @break
        @case('warning') Le serveur fonctionne normalement ; quelques points méritent d’être planifiés. @break
        @default Au moins un point demande une intervention rapide : voir « Ce qui reste à faire ».
    @endswitch
@endsection

@section('content')
    <h2>Sites hébergés</h2>
    @if (empty($sites))
        <p class="muted">Aucun site web connu sur ce serveur.</p>
    @else
        <table class="grid">
            <tr><th>Site</th><th>Connexion sécurisée</th><th>Certificat valable jusqu’au</th></tr>
            @foreach ($sites as $site)
                <tr>
                    <td>{{ $site['name'] }}@if ($site['aliases'])<div class="small muted">{{ implode(', ', $site['aliases']) }}</div>@endif</td>
                    <td>{{ $site['https'] ? 'Oui (HTTPS)' : 'Non' }}</td>
                    <td>@if ($site['cert_expires'])<span class="dot {{ $site['cert_level'] }}"></span>{{ $site['cert_expires'] }}@else<span class="muted">—</span>@endif</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>Maintenance sur la période</h2>
    @php($s = $changes_summary)
    <p>
        Du {{ $period['from'] }} au {{ $period['to'] }} :
        <strong>{{ $s['upgraded'] }}</strong> mise{{ $s['upgraded'] > 1 ? 's' : '' }} à jour de logiciels installée{{ $s['upgraded'] > 1 ? 's' : '' }},
        dont <strong>{{ $s['security'] }}</strong> correctif{{ $s['security'] > 1 ? 's' : '' }} de sécurité.
    </p>
    <p class="small muted">Les mises à jour sont relevées toutes les heures par StackCard ; l’historique commence à l’installation de son agent sur le serveur.</p>

    @if (! empty($php))
        <h2>Langage PHP</h2>
        <table class="grid">
            <tr><th>Version</th><th>Correctifs de sécurité</th><th>Jusqu’au</th></tr>
            @foreach ($php as $row)
                <tr><td>PHP {{ $row['branch'] }}</td><td><span class="dot {{ $row['level'] }}"></span>{{ $row['status'] }}</td><td>{{ $row['until'] ?? '—' }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Ce qui reste à faire</h2>
    @php($todo = array_values(array_filter($checks, fn ($c) => $c['level'] !== 'ok')))
    @if (empty($todo))
        <p>Rien pour l’instant : la maintenance courante se poursuit.</p>
    @else
        <table class="grid">
            @foreach ($todo as $check)
                <tr><td style="width:38mm"><span class="badge {{ $check['level'] }}">{{ $check['level'] === 'danger' ? 'Prioritaire' : 'À planifier' }}</span></td><td>{{ $check['text'] }}</td></tr>
            @endforeach
        </table>
    @endif
    <p class="note" style="margin-top:4mm">Le détail technique (paquets, configuration, ports) figure dans le rapport destiné au RSSI.</p>
@endsection
