@extends('includes.master')

@section('title', 'Validation '.$inventaire->reference)

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">Validation de l'inventaire {{ $inventaire->reference }}</h5>
                @include('inventaires.partials.statut')
            </div>
            <div class="card-body">
                @include('inventaires.partials.erreurs')
                @include('inventaires.partials.entete')

                <h6 class="mt-2">Récapitulatif</h6>
                @include('inventaires.partials.recapitulatif')

                {{-- D-01d : reliquats des commandes ouvertes (information ; une réception
                     non saisie se traite par une réception, jamais par une régularisation). --}}
                @php($avecReliquat = $lignes->filter(fn ($l) => ($reliquats[$l->article_id] ?? 0) > 0))
                @if ($avecReliquat->isNotEmpty())
                    <div class="alert alert-info" id="reliquats-commandes">
                        <strong>Reliquats de commandes ouvertes :</strong>
                        <ul class="mb-0">
                            @foreach ($avecReliquat as $l)
                                <li>{{ $l->article_libelle }} : {{ $reliquats[$l->article_id] }} unité(s) restant à recevoir</li>
                            @endforeach
                        </ul>
                        <small>Une réception non encore saisie doit être enregistrée comme réception, et non régularisée par l’inventaire.</small>
                    </div>
                @endif

                @if ($recap['non_comptees'] > 0)
                    <div class="alert alert-warning" id="alerte-non-comptes">
                        <i class="fas fa-exclamation-circle"></i> {{ $recap['non_comptees'] }} article(s) non compté(s) : ils ne produiront aucun mouvement. Vous pouvez rejeter l’inventaire si le comptage est jugé incomplet.
                    </div>
                @endif

                @if ($bloquants)
                    <div class="alert alert-danger" id="alerte-bloquants">
                        <strong>Validation impossible en l’état : {{ count($bloquants) }} point(s) à corriger (motif manquant ou nouveau comptage).</strong>
                        <ul class="mb-0 mt-1">
                            @foreach ($bloquants as $b)<li>{{ $b }}</li>@endforeach
                        </ul>
                        <div class="small mt-1">Rejetez l’inventaire en indiquant les corrections attendues.</div>
                    </div>
                @endif

                @if ($recap['regularisations_demandees'] > 0)
                    <div class="alert alert-info" id="alerte-regularisations">
                        <i class="fas fa-balance-scale"></i> {{ $recap['regularisations_demandees'] }} réalignement(s) de projection demandé(s) : à la validation, le stock disponible de ces articles sera aligné sur le registre.
                        Opération distincte de l’ajustement physique, sans mouvement de stock, tracée avec son motif. La validation accepte l’ensemble des réalignements ; pour en refuser un, rejetez l’inventaire.
                        <ul class="mb-0 mt-1">
                            @foreach ($lignes->where('regularisation_projection', true) as $l)
                                @php($cl = $controles[$l->id] ?? null)
                                <li>{{ $l->article_libelle }} :
                                    @if ($cl && $cl['regularisation_effective'])
                                        stock disponible actuel <strong>{{ $cl['projection'] }}</strong> → attendu après validation <strong>{{ $cl['projection_apres'] }}</strong>
                                    @elseif ($cl)
                                        sans effet (stock disponible {{ $cl['projection'] }} déjà égal au registre)
                                    @endif
                                    — motif : {{ $l->motif_regularisation }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($aParticipe)
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> Vous avez participé à cet inventaire : vous ne pouvez ni le valider ni le rejeter.</div>
                @endif

                <h6>Articles, écarts et explications</h6>
                @include('inventaires.partials.lignes')

                @include('partials.zone-actions')
                <div class="zone-actions mt-3" id="decision-inventaire">
                    @if ($peutDecider)
                        <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#modale-valider" @disabled($bloquants)>
                            <i class="fas fa-check"></i> Valider
                        </button>
                        <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#modale-rejeter"><i class="fas fa-times"></i> Rejeter</button>
                    @endif
                    <a href="{{ route('inventaires.show', $inventaire) }}" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Retour</a>
                </div>

                <h6 class="mt-4">Historique</h6>
                @include('inventaires.partials.historique')
            </div>
        </div>
    </div>

    @if ($peutDecider)
        @include('inventaires.partials.modale-confirmation', [
            'id' => 'modale-valider', 'titre' => 'Valider l’inventaire', 'action' => route('inventaires.valider', $inventaire), 'confirmer' => 'Confirmer la validation',
            'bouton' => 'btn-success', 'entete' => 'bg-success text-white',
            'corps' => '<p>La validation est <strong>définitive</strong>. Elle crée, en une seule opération :</p><ul>'
                .'<li>'.($recap['ecarts_positifs'] + $recap['ecarts_negatifs']).' mouvement(s) d’ajustement (+'.$recap['quantite_excedentaire'].' / −'.$recap['quantite_manquante'].') ;</li>'
                .'<li>'.$recap['regularisations_demandees'].' régularisation(s) de projection ;</li>'
                .'<li>aucun mouvement pour les '.$recap['ecarts_nuls'].' écart(s) nul(s) et les '.$recap['non_comptees'].' article(s) non compté(s).</li></ul>',
        ])
        @include('inventaires.partials.modale-motif', [
            'id' => 'modale-rejeter', 'titre' => 'Rejeter l’inventaire', 'action' => route('inventaires.rejeter', $inventaire), 'champ' => 'motif_rejet', 'confirmer' => 'Confirmer le rejet',
            'texte' => 'L’inventaire revient au contrôleur pour un nouveau comptage. Indiquez les articles à recompter ou les compléments attendus.',
        ])
    @endif
@endsection
