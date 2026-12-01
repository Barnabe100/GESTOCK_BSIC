{{-- Tableau de bord du ValidateurDemande (G1 à G6, Q4) : décision sur la fiche seulement ; aucun montant ni stock. --}}
@php($i = $d['indicateurs'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Validation finale des demandes</h4>
        <small class="text-muted">Dernière étape avant la livraison : vérifier les quantités accordées par le gestionnaire.</small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('demandes.validation.finale.index') }}">Ouvrir la liste de validation finale</a></div>
</div>

@if ($d['retards'] > 0)
    <div class="alert alert-warning py-2" data-alerte="retard">
        <strong>{{ $d['retards'] }} demande(s) attendent la validation finale depuis plus de {{ $d['seuil'] }} jours ouvrés.</strong>
        Délai compté depuis la validation du gestionnaire ou la dernière modification des quantités.
    </div>
@endif

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'en_attente', 'fond' => 'bg-warning text-dark', 'titre' => 'En attente de validation finale', 'valeur' => $i['en_attente'], 'detail' => 'dont '.$d['retards'].' depuis plus de '.$d['seuil'].' jours ouvrés'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'rejets', 'fond' => 'bg-danger text-white', 'titre' => 'Rejets finaux à corriger', 'valeur' => $i['rejets'], 'detail' => 'rejets actifs de votre niveau'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'validees_mois', 'fond' => 'bg-success text-white', 'titre' => 'Validées ce mois-ci', 'valeur' => $i['validees_mois'], 'detail' => e($i['mois'])])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'delai_moyen', 'fond' => 'bg-primary text-white', 'titre' => 'Délai moyen de décision',
        'valeur' => $i['delai_moyen'] === null ? '—' : number_format($i['delai_moyen'], 1, ',', ' ').' j. ouvré(s)', 'detail' => '30 derniers jours · données depuis le 29/11/2026'])
</div>

<div class="row rangee">
    <div class="col-12">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">À examiner <small>(triées par ancienneté)</small></div>
            <div class="card-body">
                <table class="table table-bordered table-sm align-middle table-empilable">
                    <thead><tr><th>Numéro</th><th>Demandeur</th><th>Entité</th><th>Objet</th><th>Lignes accordées</th><th>Signal</th><th>À l’étape depuis</th><th>Attente</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($d['file'] as $l)
                            <tr>
                                <td data-label="Numéro" class="text-nowrap">{{ $l['numero'] }}</td>
                                <td data-label="Demandeur">{{ $l['demandeur'] }}</td>
                                <td data-label="Entité"><span class="tronque" style="max-width:10rem" title="{{ $l['entite'] }}">{{ $l['entite'] }}</span></td>
                                <td data-label="Objet"><span class="tronque" style="max-width:10rem" title="{{ $l['objet'] }}">{{ $l['objet'] }}</span></td>
                                <td data-label="Lignes accordées" class="text-nowrap">{{ $l['lignes_accordees'] }} sur {{ $l['lignes'] }}
                                    @if ($l['lignes'] > $l['lignes_accordees']) <small class="text-muted">({{ $l['lignes'] - $l['lignes_accordees'] }} à zéro)</small> @endif
                                </td>
                                <td data-label="Signal">
                                    @if ($l['quantites_modifiees'])
                                        <span class="badge bg-warning text-dark" title="Quantités accordées modifiées par le gestionnaire avec motif : détail et historique sur la fiche">Quantités modifiées</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-label="À l’étape depuis" class="text-nowrap">{{ $l['depart']?->format('d/m/Y') ?? '—' }}</td>
                                <td data-label="Attente">@include('tableaux-de-bord.partials.attente', ['jours' => $l['jours'], 'enRetard' => $l['en_retard']])</td>
                                <td data-label=""><a class="btn btn-sm btn-outline-primary" href="{{ route('demandes.show', $l['ulid']) }}">Voir le détail</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="text-center">Aucune demande en attente de validation finale</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <small class="text-muted">La décision se prend uniquement sur la fiche. Les demandes dont vous êtes l’auteur ne sont pas décidables par vous.</small>
                    @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['file'], 'affiches' => count($d['file']), 'url' => route('demandes.validation.finale.index')])
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row rangee">
    <div class="col-lg-6">
        @include('tableaux-de-bord.partials.decisions', ['decisions' => $d['decisions'], 'total' => $t['decisions'], 'urlListe' => route('demandes.validation.finale.index')])
    </div>
    <div class="col-lg-6">
        @include('tableaux-de-bord.partials.circuit', ['titre' => 'Circuit des demandes (organisation)', 'circuit' => $d['circuit'], 'espace' => 'validateur-demande',
            'etapeChoisie' => $d['etape_choisie'], 'urlListe' => route('demandes.validation.finale.index')])
    </div>
</div>
