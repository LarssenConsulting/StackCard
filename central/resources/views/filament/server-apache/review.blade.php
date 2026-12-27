{{-- Content of a review's « Voir » modal. Text from the model: every string is escaped. --}}
<style>
    .sc-rv { display: grid; gap: 1rem; font-size: .875rem; }
    .sc-rv-label { font-size: .75rem; font-weight: 600; letter-spacing: .02em; text-transform: uppercase; opacity: .65; margin-bottom: .375rem; }
    .sc-rv-finding { padding: .625rem .875rem; border-radius: .75rem; border: 1px solid rgb(127 127 127 / .22); display: grid; gap: .375rem; }
    .sc-rv-head { display: flex; gap: .5rem; align-items: baseline; flex-wrap: wrap; }
    .sc-rv-badge { font-size: .75rem; font-weight: 600; padding: 0 .5rem; border-radius: .375rem; }
    .sc-rv-danger { background: rgb(220 38 38 / .12); color: rgb(220 38 38); }
    .sc-rv-warning { background: rgb(217 119 6 / .12); color: rgb(217 119 6); }
    .sc-rv-info { background: rgb(37 99 235 / .12); color: rgb(37 99 235); }
    .sc-rv-gray { background: rgb(127 127 127 / .14); }
    .sc-rv-where { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .75rem; opacity: .7; }
    .sc-rv-fix { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .75rem; white-space: pre-wrap;
        padding: .5rem .625rem; border-radius: .5rem; background: rgb(127 127 127 / .08); }
    .sc-rv-sub { opacity: .75; }
    .sc-rv-error { padding: .625rem .875rem; border-radius: .75rem; border: 1px solid rgb(220 38 38 / .45); background: rgb(220 38 38 / .08); }
</style>

<div class="sc-rv">
    @if ($review->status === 'failed')
        <div class="sc-rv-error">{{ $review->error }}</div>
    @elseif ($review->status !== 'done')
        <div class="sc-rv-sub">Analyse en cours : le résultat s’affiche ici dès qu’elle est terminée (une à deux minutes).</div>
    @else
        <div>
            <div class="sc-rv-label">Synthèse</div>
            <div>{{ $review->summary }}</div>
        </div>

        <div>
            <div class="sc-rv-label">Constats ({{ count($review->findings ?? []) }})</div>
            <div style="display:grid;gap:.5rem">
                @forelse ($review->findings ?? [] as $finding)
                    <div class="sc-rv-finding">
                        <div class="sc-rv-head">
                            <span class="sc-rv-badge sc-rv-{{ $severities[$finding['severity']]['color'] ?? 'gray' }}">{{ $severities[$finding['severity']]['label'] ?? $finding['severity'] }}</span>
                            <strong>{{ $finding['title'] }}</strong>
                            <span class="sc-rv-where">{{ $finding['file'] }}{{ $finding['line'] ? ':'.$finding['line'] : '' }}</span>
                        </div>
                        <div class="sc-rv-sub">{{ $finding['explanation'] }}</div>
                        <div class="sc-rv-fix">{{ $finding['recommendation'] }}</div>
                    </div>
                @empty
                    <div class="sc-rv-sub">Aucun constat.</div>
                @endforelse
            </div>
        </div>

        @if (! empty($review->proposed_files))
            <div>
                <div class="sc-rv-label">Fichiers proposés ({{ count($review->proposed_files) }})</div>
                @foreach ($review->proposed_files as $file)
                    <div class="sc-rv-finding" style="margin-bottom:.5rem">
                        <div class="sc-rv-where" style="opacity:1">{{ $file['path'] }}</div>
                        <ul style="margin:0;padding-left:1.25rem;list-style:disc">
                            @foreach ($file['changes'] as $change)
                                <li>{{ $change }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
                <div class="sc-rv-sub">Téléchargez-les avec « Télécharger » sur la ligne de l’analyse. Avant de remplacer un fichier : remettez les valeurs masquées (***), gardez une copie de l’original, puis <code>sudo apache2ctl configtest</code> et <code>sudo systemctl reload apache2</code>.</div>
            </div>
        @endif

        <div class="sc-rv-sub">
            {{ $review->model }} · {{ $review->driver === 'api' ? 'API' : 'claude -p' }}
            @if (isset($review->usage['input_tokens']))
                · {{ number_format($review->usage['input_tokens'], 0, ',', ' ') }} jetons lus, {{ number_format($review->usage['output_tokens'], 0, ',', ' ') }} écrits
            @endif
            @if (isset($review->usage['cost_usd']))
                · {{ number_format($review->usage['cost_usd'], 3, ',', ' ') }} $
            @endif
        </div>
    @endif
</div>
