{{-- Header of the server's « Apache » tab. Own styles: this view is not in the panel's CSS build. Every string is escaped. --}}
<style>
    .sc-ap { display: grid; gap: .75rem; margin-top: .5rem; }
    .sc-ap-tiles { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); }
    .sc-ap-tile { display: flex; flex-direction: column; gap: .375rem; min-width: 0; padding: .75rem .875rem;
        border-radius: .75rem; border: 1px solid rgb(127 127 127 / .22); }
    .sc-ap-label { font-size: .75rem; font-weight: 600; letter-spacing: .02em; text-transform: uppercase; opacity: .65; }
    .sc-ap-value { font-size: 1rem; font-weight: 600; overflow-wrap: anywhere; }
    .sc-ap-sub { font-size: .8125rem; opacity: .75; }
    .sc-ap-chips { display: flex; flex-wrap: wrap; gap: .25rem; }
    .sc-ap-chip { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .75rem; line-height: 1.125rem;
        padding: 0 .375rem; border-radius: .375rem; background: rgb(127 127 127 / .14); }
    .sc-ap-files { border-radius: .75rem; border: 1px solid rgb(127 127 127 / .22); overflow: hidden; }
    .sc-ap-files details + details { border-top: 1px solid rgb(127 127 127 / .18); }
    .sc-ap-files summary { display: flex; gap: .75rem; justify-content: space-between; align-items: baseline; cursor: pointer;
        padding: .5rem .875rem; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .8125rem; }
    .sc-ap-files summary span:last-child { font-family: inherit; opacity: .65; white-space: nowrap; }
    .sc-ap-files pre { margin: 0; padding: .75rem .875rem; max-height: 32rem; overflow: auto; font-size: .75rem; line-height: 1.125rem;
        background: rgb(127 127 127 / .07); white-space: pre; tab-size: 4; }
    .sc-ap-note { padding: .625rem .875rem; border-radius: .75rem; font-size: .8125rem; border: 1px solid rgb(127 127 127 / .22); }
    .sc-ap-warn { color: rgb(217 119 6); }
</style>

<div class="sc-ap">
    <div class="sc-ap-tiles">
        <div class="sc-ap-tile">
            <span class="sc-ap-label">Version</span>
            <span class="sc-ap-value">{{ $version ?? '—' }}</span>
            @if ($package)
                <span class="sc-ap-sub">paquet {{ $package }}</span>
            @endif
            @if ($update)
                <span class="sc-ap-sub sc-ap-warn">{{ $update }}</span>
            @endif
        </div>
        <div class="sc-ap-tile">
            <span class="sc-ap-label">Modules chargés ({{ count($modules) }})</span>
            <div class="sc-ap-chips">
                @forelse ($modules as $module)
                    <code class="sc-ap-chip">{{ $module }}</code>
                @empty
                    <span class="sc-ap-sub">inconnus</span>
                @endforelse
            </div>
        </div>
    </div>

    @if ($files === null)
        <div class="sc-ap-note">
            Fichiers de configuration inconnus : ils remontent à partir de l’agent 0.11 (mettez l’agent à jour, puis attendez son prochain envoi).
        </div>
    @else
        <div>
            <div class="sc-ap-label" style="margin-bottom:.375rem">Fichiers chargés par Apache, dans l’ordre ({{ count($files) }})</div>
            <div class="sc-ap-files">
                @foreach ($files as $file)
                    <details>
                        <summary>
                            <span>{{ $file['path'] }}</span>
                            <span>
                                @if ($file['too_large'])
                                    {{ $file['size_label'] }} · trop volumineux, non envoyé
                                @elseif ($file['hidden'])
                                    {{ $file['size_label'] }} · contenu réservé aux admins
                                @elseif ($file['content'] === null)
                                    illisible
                                @else
                                    {{ $file['size_label'] }}
                                @endif
                            </span>
                        </summary>
                        @if ($file['content'] !== null)
                            <pre>{{ $file['content'] }}</pre>
                        @endif
                    </details>
                @endforeach
            </div>
            <div class="sc-ap-sub" style="margin-top:.375rem">Les valeurs sensibles (mots de passe, jetons, en-têtes d’identification) sont remplacées par *** sur le serveur, avant l’envoi.</div>
        </div>
    @endif
</div>
