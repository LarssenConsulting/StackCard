{{-- Shared frame of the server reports (dompdf: CSS 2.1, tables for layout, no remote resource). Every value is escaped. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>@yield('title') — {{ $server['name'] }}</title>
<style>
    @page { margin: 22mm 16mm 20mm 16mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; color: #1f2937; line-height: 1.45; }
    h1 { font-size: 19pt; margin: 0 0 2mm; color: #111827; }
    h2 { font-size: 12.5pt; margin: 8mm 0 2.5mm; color: #111827; border-bottom: 1px solid #e5e7eb; padding-bottom: 1.2mm; }
    h3 { font-size: 10.5pt; margin: 4mm 0 1.5mm; }
    p { margin: 0 0 2mm; }
    table { width: 100%; border-collapse: collapse; }
    .grid td { border-bottom: 1px solid #eef0f3; padding: 1.6mm 2mm; vertical-align: top; }
    .grid th { text-align: left; font-size: 8pt; text-transform: uppercase; color: #6b7280; padding: 1.4mm 2mm; border-bottom: 1px solid #d1d5db; }
    .mono { font-family: "DejaVu Sans Mono", monospace; font-size: 8.3pt; }
    .muted { color: #6b7280; }
    .small { font-size: 8pt; }
    .badge { display: inline-block; padding: 0.4mm 2mm; border-radius: 2mm; font-size: 8pt; font-weight: bold; color: #fff; }
    .ok { background: #15803d; } .warning { background: #c2410c; } .danger { background: #b91c1c; } .neutral { background: #6b7280; }
    .dot { display: inline-block; width: 3mm; height: 3mm; border-radius: 1.5mm; margin-right: 1.5mm; }
    .header td { vertical-align: middle; }
    .header img { max-height: 16mm; max-width: 55mm; }
    .meta td { padding: 0.8mm 0; } .meta td.k { width: 32mm; color: #6b7280; }
    .overall { border-radius: 3mm; padding: 4mm 5mm; margin: 5mm 0 2mm; color: #fff; }
    .overall .title { font-size: 13pt; font-weight: bold; }
    .note { background: #f3f4f6; border-radius: 2mm; padding: 2.5mm 3.5mm; font-size: 8.5pt; }
    .footer { position: fixed; bottom: -13mm; left: 0; right: 0; font-size: 7pt; color: #9ca3af; }
</style>
</head>
<body>
<div class="footer">Document confidentiel{{ $company['name'] ? ' — '.$company['name'] : '' }} · généré le {{ $generated_at }} par StackCard</div>

<table class="header">
    <tr>
        <td>
            @if ($company['logo'])<img src="{{ $company['logo'] }}" alt="">@endif
            @if ($company['name'])<div style="font-weight:bold;margin-top:1mm">{{ $company['name'] }}</div>@endif
            @if ($company['details'])<div class="small muted">{!! nl2br(e($company['details'])) !!}</div>@endif
        </td>
        <td style="text-align:right">
            @if ($client && $client['logo'])<img src="{{ $client['logo'] }}" alt="">@endif
            @if ($client)<div style="font-weight:bold;margin-top:1mm">{{ $client['name'] }}</div>@endif
        </td>
    </tr>
</table>

<div style="margin-top:9mm">
    <h1>@yield('title')</h1>
    <table class="meta">
        <tr><td class="k">Serveur</td><td><strong>{{ $server['name'] }}</strong>{{ $server['host'] ? ' ('.$server['host'].')' : '' }}</td></tr>
        @if ($client)<tr><td class="k">Client</td><td>{{ $client['name'] }}</td></tr>@endif
        <tr><td class="k">Période</td><td>du {{ $period['from'] }} au {{ $period['to'] }}</td></tr>
        <tr><td class="k">Généré le</td><td>{{ $generated_at }}</td></tr>
        @yield('meta')
    </table>
</div>

<div class="overall {{ $overall }}">
    <div class="title">État général : {{ $levels[$overall]['label'] }}</div>
    <div>@yield('overall_text')</div>
</div>

<h2>Synthèse</h2>
<table class="grid">
    @foreach ($checks as $check)
        <tr>
            <td style="width:38mm"><span class="dot {{ $check['level'] }}"></span><strong>{{ $check['label'] }}</strong></td>
            <td>{{ $check['text'] }}</td>
        </tr>
    @endforeach
</table>

@yield('content')
</body>
</html>
