{{-- Tableau de bord du Supérieur (B1 à B8, Q4) : périmètre strict, aucune décision depuis cette page. --}}
@php($i = $d['indicateurs'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Validation hiérarchique</h4>
        <small class="text-muted">
            Périmètre :
            @if ($d['perimetre']['titulaire'])
                {{ $d['perimetre']['titulaire'] }}
            @elseif ($d['perimetre']['suspendu_jusquau'])
                aucun : vous êtes remplacé jusqu’au {{ $d['perimetre']['suspendu_jusquau']->format('d/m/Y') }}
            @elseif ($d['perimetre']['remplacements'] === [])
                aucune entité de validation
            @endif
            @foreach ($d['perimetre']['remplacements'] as $r)
                @if (! $loop->first || $d['perimetre']['titulaire']) · @endif
                {{ $r['libelle'] }} (remplacement temporaire officiel de {{ $r['remplace'] }}, jusqu’au {{ $r['fin']->format('d/m/Y') }})
            @endforeach
        </small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('demandes.superieur') }}">Ouvrir la liste à valider</a></div>
</div>

@if ($d['retards'] > 0)
    <div class="alert alert-warning py-2" data-alerte="retard">
        <strong>{{ $d['retards'] }} demande(s) attendent votre décision depuis plus de {{ $d['seuil'] }} jours ouvrés.</strong>
        Jours ouvrés : hors samedis, dimanches et jours fériés ; délai compté depuis la dernière soumission.
    </div>
@endif

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'en_attente', 'fond' => 'bg-warning text-dark', 'titre' => 'En attente de votre validation', 'valeur' => $i['en_attente'],
        'detail' => 'dont '.$d['retards'].' depuis plus de '.$d['seuil'].' jours ouvrés'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'rejets', 'fond' => 'bg-danger text-white', 'titre' => 'Rejets à corriger (votre niveau)', 'valeur' => $i['rejets'],
        'detail' => 'rejets actifs du niveau supérieur'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'validees_mois', 'fond' => 'bg-success text-white', 'titre' => 'Validées ce mois-ci', 'valeur' => $i['validees_mois'],
        'detail' => e($i['mois']).', votre périmètre'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'delai_moyen', 'fond' => 'bg-primary text-white', 'titre' => 'Délai moyen de décision',
        'valeur' => $i['delai_moyen'] === null ? '—' : number_format($i['delai_moyen'], 1, ',', ' ').' j. ouvré(s)',
        'detail' => '30 derniers jours · données disponibles depuis le 29/11/2026'])
</div>

<div class="row rangee">
    <div class="col-12">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">À examiner en priorité <small>(triées par ancienneté)</small></div>
            <div class="card-body">
                <table class="table table-bordered table-sm align-middle table-empilable">
                    <thead><tr><th>Numéro</th><th>Demandeur</th><th>Entité</th><th>Objet</th><th>Soumise le</th><th>Attente</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse ($d['file'] as $l)
                            <tr>
                                <td data-label="Numéro" class="text-nowrap">{{ $l['numero'] }}</td>
                                <td data-label="Demandeur">{{ $l['demandeur'] }}</td>
                                <td data-label="Entité"><span class="tronque" title="{{ $l['entite'] }}">{{ $l['entite'] }}</span></td>
                                <td data-label="Objet"><span class="tronque" title="{{ $l['objet'] }}">{{ $l['objet'] }}</span></td>
                                <td data-label="Soumise le" class="text-nowrap">{{ $l['depart']?->format('d/m/Y') ?? '—' }}</td>
                                <td data-label="Attente">@include('tableaux-de-bord.partials.attente', ['jours' => $l['jours'], 'enRetard' => $l['en_retard']])</td>
                                <td data-label=""><a class="btn btn-sm btn-outline-primary" href="{{ route('demandes.show', $l['ulid']) }}">Voir le détail</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center">Aucune demande en attente de votre validation</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <small class="text-muted">La décision se prend sur la fiche, avec les contrôles serveur existants. Vos propres demandes n’apparaissent jamais dans cette file.</small>
                    @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['file'], 'affiches' => count($d['file']), 'url' => route('demandes.superieur')])
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row rangee">
    <div class="col-lg-6">
        @include('tableaux-de-bord.partials.circuit', ['titre' => 'Circuit des demandes de votre périmètre', 'circuit' => $d['circuit'], 'espace' => 'superieur',
            'etapeChoisie' => $d['etape_choisie'], 'urlListe' => route('demandes.superieur')])
    </div>
    <div class="col-lg-6">
        @include('tableaux-de-bord.partials.decisions', ['decisions' => $d['decisions'], 'total' => $t['decisions'], 'urlListe' => route('demandes.superieur')])
    </div>
</div>
