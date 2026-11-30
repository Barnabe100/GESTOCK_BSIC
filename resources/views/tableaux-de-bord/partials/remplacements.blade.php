{{-- P-ADM : remplacements officiels en vigueur expirant prochainement. --}}
@foreach ($remplacements['expirant'] as $r)
    <div class="alert alert-warning" data-alerte="remplacement">
        <strong>Le remplacement temporaire de {{ $r['entite'] }} expire
            {{ $r['jours_restants'] === 0 ? 'aujourd’hui' : 'dans '.$r['jours_restants'].' jour'.($r['jours_restants'] > 1 ? 's' : '') }}</strong>
        ({{ $r['remplacant'] }}, date de fin : {{ $r['fin']->format('d/m/Y') }}).
    </div>
@endforeach
