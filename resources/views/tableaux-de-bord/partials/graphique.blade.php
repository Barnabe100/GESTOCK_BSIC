{{-- Graphique SVG rendu côté serveur ; valeurs affichées et rappelées au survol. --}}
<svg viewBox="0 0 {{ $g['largeur'] }} {{ $g['hauteur'] }}" width="100%" role="img" aria-label="{{ $libelle }}">
    <line x1="8" y1="{{ $g['base'] }}" x2="{{ $g['largeur'] - 8 }}" y2="{{ $g['base'] }}" stroke="#ced4da" />
    @foreach ($g['barres'] as $b)
        <rect x="{{ $b['x'] }}" y="{{ $b['y'] }}" width="{{ $b['largeur'] }}" height="{{ $b['hauteur'] }}" fill="{{ $b['couleur'] }}"><title>{{ $b['titre'] }}</title></rect>
        <text x="{{ $b['tx'] }}" y="{{ $b['ty'] }}" font-size="10" text-anchor="middle" fill="#212529">{{ $b['valeur'] }}</text>
    @endforeach
    @foreach ($g['courbes'] as $c)
        <polyline fill="none" stroke="{{ $c['couleur'] }}" stroke-width="3" points="{{ $c['trace'] }}" />
        @foreach ($c['points'] as $p)
            <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="3" fill="{{ $c['couleur'] }}"><title>{{ $p['titre'] }}</title></circle>
            <text x="{{ $p['x'] }}" y="{{ $p['y'] - 9 }}" font-size="10" font-weight="700" text-anchor="middle" fill="{{ $c['couleur'] }}">{{ $p['valeur'] }}</text>
        @endforeach
    @endforeach
    @foreach ($g['etiquettes'] as $e)
        <text x="{{ $e['x'] }}" y="{{ $e['y'] }}" font-size="10" text-anchor="middle" fill="#6c757d">{{ $e['texte'] }}</text>
    @endforeach
</svg>
<div class="small text-muted">
    @foreach ($g['legende'] as $l)
        <span class="me-3"><span class="d-inline-block me-1" style="width:10px;height:10px;background:{{ $l['couleur'] }}"></span>{{ $l['libelle'] }}</span>
    @endforeach
    <span>Valeurs affichées et rappelées au survol</span>
</div>
