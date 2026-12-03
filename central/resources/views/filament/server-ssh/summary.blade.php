{{-- Header of the server's « SSH » tab. Own styles: this view is not in the panel's CSS build. --}}
<style>
    .sc-ssh { display: grid; gap: .75rem; margin-top: .5rem; }
    .sc-ssh-tiles { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); }
    .sc-ssh-tile { display: flex; flex-direction: column; align-items: flex-start; gap: .375rem; min-width: 0;
        padding: .75rem .875rem; border-radius: .75rem; border: 1px solid rgb(127 127 127 / .22); }
    .sc-ssh-label { font-size: .75rem; font-weight: 600; letter-spacing: .02em; text-transform: uppercase; opacity: .65; }
    .sc-ssh-value { font-size: 1.25rem; font-weight: 600; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .sc-ssh-sub { font-size: .8125rem; opacity: .75; overflow-wrap: anywhere; }
    .sc-ssh-lists { display: grid; gap: .5rem; }
    .sc-ssh-list { display: grid; grid-template-columns: 12rem 1fr; gap: .5rem; align-items: start; font-size: .8125rem; }
    .sc-ssh-chips { display: flex; flex-wrap: wrap; gap: .25rem; }
    .sc-ssh-chip { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .75rem; line-height: 1.125rem;
        padding: 0 .375rem; border-radius: .375rem; background: rgb(127 127 127 / .14); overflow-wrap: anywhere; }
    .sc-ssh-chip-pq { background: rgb(22 163 74 / .18); }
    .sc-ssh-chip-rsa { background: rgb(217 119 6 / .22); }
    .sc-ssh-error { padding: .625rem .875rem; border-radius: .75rem; font-size: .8125rem;
        border: 1px solid rgb(220 38 38 / .45); background: rgb(220 38 38 / .08); }
    @media (max-width: 40rem) { .sc-ssh-list { grid-template-columns: 1fr; } }
</style>

<div class="sc-ssh">
    <div class="sc-ssh-tiles">
        <div class="sc-ssh-tile">
            <span class="sc-ssh-label">OpenSSH</span>
            <span class="sc-ssh-value">{{ $version ?? '—' }}</span>
            @if ($build !== null)
                <span class="sc-ssh-sub">{{ $build }}</span>
            @endif
            @if ($openssl !== null)
                <span class="sc-ssh-sub">{{ $openssl }}</span>
            @endif
            @if ($collectedAt !== null)
                <span class="sc-ssh-sub">relevé le {{ $collectedAt }}</span>
            @endif
        </div>

        <div class="sc-ssh-tile">
            <span class="sc-ssh-label">Échange de clés</span>
            <x-filament::badge :color="$pq['color']">{{ $pq['label'] }}</x-filament::badge>
            @if ($pqOffered !== [])
                <div class="sc-ssh-chips">
                    @foreach ($pqOffered as $name)
                        <code class="sc-ssh-chip sc-ssh-chip-pq">{{ $name }}</code>
                    @endforeach
                </div>
            @elseif ($pq['color'] === 'danger')
                <span class="sc-ssh-sub">mlkem768x25519 dès OpenSSH 9.9, sntrup761x25519 dès 8.5</span>
            @endif
            @if ($version !== null)
                <span class="sc-ssh-sub">Clé hôte post-quantique :
                    @if ($pqHostKeys === [])
                        aucune
                    @else
                        @foreach ($pqHostKeys as $type)
                            <code class="sc-ssh-chip sc-ssh-chip-pq">{{ $type }}</code>
                        @endforeach
                    @endif
                </span>
            @endif
        </div>

        <div class="sc-ssh-tile">
            <span class="sc-ssh-label">RSA</span>
            @if ($rsaUserAccepted === null)
                <span class="sc-ssh-value">—</span>
            @else
                <span class="sc-ssh-sub">
                    Clé hôte RSA :
                    @if ($rsaHostKeys === [])
                        aucune
                    @else
                        @foreach ($rsaHostKeys as $key)
                            {{ $key['bits'] !== null ? $key['bits'].' bits' : 'taille inconnue' }}@if (! $loop->last), @endif
                        @endforeach
                    @endif
                </span>
                <span class="sc-ssh-sub">Clés utilisateur RSA : {{ $rsaUserAccepted ? 'acceptées' : 'refusées' }}</span>
            @endif
            @if ($rsaAuthorizedKeys !== null)
                <span class="sc-ssh-sub">{{ $rsaAuthorizedKeys }} clé(s) RSA dans les authorized_keys</span>
            @endif
        </div>

        <div class="sc-ssh-tile">
            <span class="sc-ssh-label">Authentification</span>
            <span class="sc-ssh-sub">PermitRootLogin : <code class="sc-ssh-chip">{{ $rootLogin ?? '—' }}</code></span>
            <span class="sc-ssh-sub">PasswordAuthentication : <code class="sc-ssh-chip">{{ $passwordAuth ?? '—' }}</code></span>
        </div>
    </div>

    @if ($lists !== [])
        <div class="sc-ssh-lists">
            @foreach ($lists as $list)
                <div class="sc-ssh-list">
                    <span class="sc-ssh-label">{{ $list['label'] }}</span>
                    <div class="sc-ssh-chips">
                        @foreach ($list['values'] as $value)
                            <code @class(['sc-ssh-chip', 'sc-ssh-chip-pq' => $value['tone'] === 'pq', 'sc-ssh-chip-rsa' => $value['tone'] === 'rsa'])>{{ $value['name'] }}</code>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    @if ($error !== null)
        <div class="sc-ssh-error" role="status">
            <strong>Dernière lecture SSH en erreur :</strong> {{ $error }}
        </div>
    @endif
</div>
