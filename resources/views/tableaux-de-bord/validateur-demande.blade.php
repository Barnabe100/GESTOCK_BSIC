{{-- Tableau de bord du ValidateurDemande (G1 à G6, Q4) : décision sur la fiche seulement ; aucun montant ni stock. --}}
@php($i = $d['indicateurs'])

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">Validation finale des demandes</h4>
        <small class="text-muted">Dernière étape avant la livraison : vérifier les quantités accordées par le gestionnaire.</small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('demandes.validation.finale.index') }}">Ouvrir la liste de validation finale</a></div>
</div>

@if ($d['retards'] > 0)
    <div class="alert alert-warning" data-alerte="retard">
        <strong>{{ $d['retards'] }} demande(s) attendent la validation finale depuis plus de {{ $d['seuil'] }} jours ouvrés.</strong>
        Délai compté depuis la validation du gestionnaire ou la dernière modification des quantités.
    </div>
@endif

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'en_attente', 'fond' => 'bg-warning text-dark', 'titre' => 'En attente de validation finale', 'valeur' => $i['en_attente'], 'detail' => 'dont '.$d['retards'].' depuis plus de '.$d['seuil'].' jours ouvrés'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'rejets', 'fond' => 'bg-danger text-white', 'titre' => 'Rejets finaux à corriger', 'valeur' => $i['rejets'], 'detail' => 'rejets actifs de votre niveau'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'validees_mois', 'fond' => 'bg-success text-white', 'titre' => 'Validées ce mois-ci', 'valeur' => $i['validees_mois'], 'detail' => e($i['mois'])])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'delai_moyen', 'fond' => 'bg-primary text-white', 'titre' => 'Délai moyen de décision',
        'valeur' => $i['delai_moyen'] === null ? '—' : number_format($i['delai_moyen'], 1, ',', ' ').' j. ouvré(s)', 'detail' => '30 derniers jours · données depuis le 29/11/2026'])
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-primary text-white">À examiner <small>(triées par ancienneté)</small></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-bordered align-middle">
                <thead><tr><th>Numéro</th><th>Demandeur</th><th>Entité</th><th>Objet</th><th>Lignes accordées</th><th>Signal</th><th>À l’étape depuis</th><th>Attente</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($d['file'] as $l)
                        <tr>
                            <td class="text-nowrap">{{ $l['numero'] }}</td>
                            <td>{{ $l['demandeur'] }}</td>
                            <td>{{ $l['entite'] }}</td>
                            <td>{{ $l['objet'] }}</td>
                            <td class="text-nowrap">{{ $l['lignes_accordees'] }} sur {{ $l['lignes'] }}
                                @if ($l['lignes'] > $l['lignes_accordees']) <small class="text-muted">({{ $l['lignes'] - $l['lignes_accordees'] }} à zéro)</small> @endif
                            </td>
                            <td>
                                @if ($l['quantites_modifiees'])
                                    <span class="badge bg-warning text-dark" title="Quantités accordées modifiées par le gestionnaire avec motif : détail et historique sur la fiche">Quantités modifiées</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $l['depart']?->format('d/m/Y') ?? '—' }}</td>
                            <td>@include('tableaux-de-bord.partials.attente', ['jours' => $l['jours'], 'enRetard' => $l['en_retard']])</td>
                            <td><a class="btn btn-sm btn-outline-primary" href="{{ route('demandes.show', $l['ulid']) }}">Voir le détail</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center">Aucune demande en attente de validation finale</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <small class="text-muted">La décision se prend uniquement sur la fiche (quantités accordées, historique, motifs). Les demandes dont vous êtes l’auteur ne sont pas décidables par vous.</small>
    </div>
</div>

<div class="row">
    <div class="col-lg-5">
        @include('tableaux-de-bord.partials.decisions', ['decisions' => $d['decisions']])
    </div>
    <div class="col-lg-7">
        @include('tableaux-de-bord.partials.circuit', ['titre' => 'Circuit des demandes (organisation)', 'circuit' => $d['circuit'], 'espace' => 'validateur-demande', 'etapeChoisie' => $d['etape_choisie']])
    </div>
</div>
