{{-- Jours ouvrés écoulés depuis le départ du délai (Q4). --}}
@if ($jours === null)
    <span class="badge bg-light text-dark" title="Départ du délai non enregistré dans le journal">—</span>
@else
    <span class="badge {{ $enRetard ? 'bg-danger' : ($jours > 0 ? 'bg-warning text-dark' : 'bg-light text-dark') }}">
        {{ $jours }} j. ouvré{{ $jours > 1 ? 's' : '' }}
    </span>
@endif
