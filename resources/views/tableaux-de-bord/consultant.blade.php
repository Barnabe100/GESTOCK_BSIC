{{-- Tableau de bord du Consultant (D1 à D9, D-P1) : lecture seule. --}}
@php($i = $d['indicateurs'])
@php($f = $d['filtres'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Consultation et analyse</h4>
        <small class="text-muted">Lecture seule : aucune action de modification n’est proposée.</small>
    </div>
    <span class="badge bg-secondary">Lecture seule</span>
</div>

@if ($d['erreur_filtres'])
    <div class="alert alert-warning py-2">{{ $d['erreur_filtres'] }}</div>
@endif

<form method="GET" action="{{ route('dashboard') }}" class="card shadow-sm border-0 mb-3" id="filtres-consultant">
    <div class="card-body row g-2 align-items-end">
        <input type="hidden" name="espace" value="consultant">
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="date_debut">Date de début</label>
            <input type="date" class="form-control" id="date_debut" name="date_debut" value="{{ $f['debut']->format('Y-m-d') }}">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label small mb-1" for="date_fin">Date de fin</label>
            <input type="date" class="form-control" id="date_fin" name="date_fin" value="{{ $f['fin']->format('Y-m-d') }}">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="categorie">Catégorie</label>
            <select class="form-select" id="categorie" name="categorie">
                <option value="">Toutes</option>
                @foreach ($d['categories'] as $c)
                    <option value="{{ $c['id'] }}" @selected($f['categorie'] === $c['id'])>{{ $c['libelle'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="article">Article</label>
            <select class="form-select" id="article" name="article">
                <option value="">Tous</option>
                @foreach ($d['articles'] as $a)
                    <option value="{{ $a['id'] }}" @selected($f['article'] === $a['id'])>{{ $a['libelle'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-md-2">
            <button class="btn btn-primary w-100" type="submit">Appliquer</button>
        </div>
        <small class="text-muted">
            Période {{ $f['initiale'] ? 'initiale : 12 mois glissants' : 'choisie' }} (du {{ $f['debut']->format('d/m/Y') }} au {{ $f['fin']->format('d/m/Y') }}).
            Entrées, sorties, commandes réceptionnées et demandes clôturées suivent la période ; les articles critiques reflètent l’état actuel du stock.
        </small>
    </div>
</form>

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl', 'cle' => 'entrees', 'fond' => 'bg-success text-white', 'titre' => 'Entrées de stock', 'valeur' => number_format($i['entrees'], 0, ',', ' '), 'detail' => 'unités reçues sur la période · organisation'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl', 'cle' => 'sorties', 'fond' => 'bg-danger text-white', 'titre' => 'Sorties de stock', 'valeur' => number_format($i['sorties'], 0, ',', ' '), 'detail' => 'SORTIE et REBUT sur la période · organisation'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl', 'cle' => 'critiques', 'fond' => 'bg-warning text-dark', 'titre' => 'Articles en stock critique', 'valeur' => $i['critiques'], 'detail' => 'état actuel · dont '.$i['ruptures'].' en rupture · hors articles jamais paramétrés'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-6 col-xl', 'cle' => 'commandes_receptionnees', 'fond' => 'bg-info text-dark', 'titre' => 'Commandes réceptionnées', 'valeur' => $i['commandes_receptionnees'], 'detail' => 'sur la période · nombre seulement'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-12 col-lg-6 col-xl', 'cle' => 'cloturees_entite', 'fond' => 'bg-secondary text-white', 'titre' => 'Demandes clôturées de votre entité', 'valeur' => $i['cloturees_entite'], 'detail' => 'sur la période · '.e($d['entite'])])
</div>

<div class="row rangee">
    <div class="col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Entrées et sorties : 12 mois glissants (organisation)</div>
            <div class="card-body">
                @include('tableaux-de-bord.partials.graphique', ['libelle' => 'Entrées et sorties sur douze mois', 'g' => \App\TableauxDeBord\GraphiqueSvg::construire($d['graphique']['mois'], [
                    ['libelle' => 'Entrées', 'couleur' => '#198754', 'valeurs' => $d['graphique']['entrees'], 'forme' => 'courbe'],
                    ['libelle' => 'Sorties (SORTIE et REBUT)', 'couleur' => '#dc3545', 'valeurs' => $d['graphique']['sorties'], 'forme' => 'courbe'],
                ])])
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">Derniers mouvements de stock</div>
            <div class="card-body">
                <table class="table table-bordered table-sm table-empilable">
                    <thead><tr><th>Date</th><th>Type</th><th>Article</th><th>Quantité</th><th>Origine</th></tr></thead>
                    <tbody>
                        @forelse ($d['derniers_mouvements'] as $m)
                            <tr>
                                <td data-label="Date" class="text-nowrap">{{ $m['date']->format('d/m/Y') }}</td>
                                <td data-label="Type"><span class="badge {{ ['ENTREE' => 'bg-success', 'SORTIE' => 'bg-danger'][$m['type']] ?? 'bg-secondary' }}">{{ ['ENTREE' => 'Entrée', 'SORTIE' => 'Sortie', 'REBUT' => 'Rebut'][$m['type']] ?? $m['type'] }}</span></td>
                                <td data-label="Article"><span class="tronque" style="max-width:9rem" title="{{ $m['article'] }}">{{ $m['article'] }}</span></td>
                                <td data-label="Quantité">{{ $m['quantite'] }}</td>
                                <td data-label="Origine"><span class="tronque" style="max-width:10rem" title="{{ $m['origine'] }}">{{ $m['origine'] }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center">Aucun mouvement sur la période</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['derniers_mouvements'], 'affiches' => count($d['derniers_mouvements']), 'url' => route('mouvements.index')])
            </div>
        </div>
    </div>
</div>

<div class="row rangee">
    <div class="col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white">Articles les plus demandés (votre agence ou département)</div>
            <div class="card-body">
                <table class="table table-bordered table-sm table-empilable">
                    <thead><tr><th>Article</th><th>Quantité totale demandée</th><th>Nombre de demandes</th></tr></thead>
                    <tbody>
                        @forelse ($d['top_articles'] as $a)
                            <tr>
                                <td data-label="Article"><span class="tronque" title="{{ $a['libelle'] }}">{{ $a['libelle'] }}</span></td>
                                <td data-label="Quantité totale">{{ $a['quantite'] }}</td>
                                <td data-label="Demandes">{{ $a['demandes'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-center">Aucune demande sur la période</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['top_articles'], 'affiches' => count($d['top_articles']), 'url' => route('etats.index')])
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Consultations disponibles</div>
            <div class="card-body">
                <div class="row row-cols-1 row-cols-sm-2 g-2">
                    @can('voir-etats') <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('etats.index') }}">États</a></div> @endcan
                    @can('voir-mouvements') <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('mouvements.index') }}">Mouvements de stock</a></div> @endcan
                    @can('voir-commandes') <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('commandes.index') }}">Commandes réceptionnées</a></div> @endcan
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('demandes.organisation') }}">Demandes de votre entité</a></div>
                </div>
            </div>
        </div>
    </div>
</div>
