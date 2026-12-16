{{-- Récapitulatif des comptages (instantanés figés, calculés par AnalyseInventaire). --}}
<div class="row g-2 mb-3" id="recapitulatif-inventaire">
    @foreach ([
        ['Articles', $recap['total'], 'text-bg-light'],
        ['Comptés', $recap['comptees'], 'text-bg-light'],
        ['Non comptés', $recap['non_comptees'], $recap['non_comptees'] ? 'text-bg-warning' : 'text-bg-light'],
        ['Écarts positifs (surplus)', $recap['ecarts_positifs'], 'text-bg-light'],
        ['Écarts négatifs (manques)', $recap['ecarts_negatifs'], 'text-bg-light'],
        ['Écarts nuls', $recap['ecarts_nuls'], 'text-bg-light'],
        ['Quantité excédentaire', '+'.$recap['quantite_excedentaire'], 'text-bg-light'],
        ['Quantité manquante', '−'.$recap['quantite_manquante'], 'text-bg-light'],
        ['Écarts disponible / registre', $recap['incoherences_projection'], $recap['incoherences_projection'] ? 'text-bg-warning' : 'text-bg-light'],
        ['Régularisations demandées', $recap['regularisations_demandees'], 'text-bg-light'],
    ] as [$libelle, $valeur, $classe])
        <div class="col-6 col-md-4 col-xl">
            <div class="card h-100 {{ $classe }}">
                <div class="card-body p-2 text-center">
                    <div class="small">{{ $libelle }}</div>
                    <div class="fs-5 fw-bold">{{ $valeur }}</div>
                </div>
            </div>
        </div>
    @endforeach
</div>
@if ($recap['ecarts_sans_motif'] > 0)
    <div class="alert alert-light border small py-2">
        <i class="fas fa-info-circle"></i> {{ $recap['ecarts_sans_motif'] }} écart(s) sans motif renseigné.
    </div>
@endif
