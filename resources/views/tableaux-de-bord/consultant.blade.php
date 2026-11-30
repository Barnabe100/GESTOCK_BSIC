{{-- Tableau de bord du Consultant (D1 à D9, D-P1) : lecture seule. --}}
@php($i = $d['indicateurs'])
@php($f = $d['filtres'])

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">Consultation et analyse</h4>
        <small class="text-muted">Lecture seule : aucune action de modification n’est proposée.</small>
    </div>
    <span class="badge bg-secondary">Lecture seule</span>
</div>

@if ($d['erreur_filtres'])
    <div class="alert alert-warning">{{ $d['erreur_filtres'] }}</div>
@endif

<form method="GET" action="{{ route('dashboard') }}" class="card shadow-sm border-0 mb-3" id="filtres-consultant">
    <div class="card-body row g-2 align-items-end">
        <input type="hidden" name="espace" value="consultant">
        <div class="col-md-3">
            <label class="form-label small" for="date_debut">Date de début</label>
            <input type="date" class="form-control" id="date_debut" name="date_debut" value="{{ $f['debut']->format('Y-m-d') }}">
        </div>
        <div class="col-md-3">
            <label class="form-label small" for="date_fin">Date de fin</label>
            <input type="date" class="form-control" id="date_fin" name="date_fin" value="{{ $f['fin']->format('Y-m-d') }}">
        </div>
        <div class="col-md-2">
            <label class="form-label small" for="categorie">Catégorie</label>
            <select class="form-select" id="categorie" name="categorie">
                <option value="">Toutes</option>
                @foreach ($d['categories'] as $c)
                    <option value="{{ $c['id'] }}" @selected($f['categorie'] === $c['id'])>{{ $c['libelle'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small" for="article">Article</label>
            <select class="form-select" id="article" name="article">
                <option value="">Tous</option>
                @foreach ($d['articles'] as $a)
                    <option value="{{ $a['id'] }}" @selected($f['article'] === $a['id'])>{{ $a['libelle'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <button class="btn btn-primary w-100" type="submit">Appliquer</button>
        </div>
        <small class="text-muted">
            Période {{ $f['initiale'] ? 'initiale : 12 mois glissants' : 'choisie' }} (du {{ $f['debut']->format('d/m/Y') }} au {{ $f['fin']->format('d/m/Y') }}).
            Entrées, sorties, commandes réceptionnées et demandes clôturées suivent la période choisie ; les articles critiques reflètent l’état actuel du stock.
        </small>
    </div>
</form>

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'entrees', 'fond' => 'bg-success text-white', 'titre' => 'Entrées de stock', 'valeur' => number_format($i['entrees'], 0, ',', ' '), 'detail' => 'unités reçues sur la période choisie · organisation'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'sorties', 'fond' => 'bg-danger text-white', 'titre' => 'Sorties de stock', 'valeur' => number_format($i['sorties'], 0, ',', ' '), 'detail' => 'SORTIE et REBUT sur la période choisie · organisation'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'critiques', 'fond' => 'bg-warning text-dark', 'titre' => 'Articles en stock critique', 'valeur' => $i['critiques'], 'detail' => 'état actuel, indépendant de la période · dont '.$i['ruptures'].' en rupture · hors articles jamais paramétrés'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'commandes_receptionnees', 'fond' => 'bg-info text-dark', 'titre' => 'Commandes réceptionnées', 'valeur' => $i['commandes_receptionnees'], 'detail' => 'sur la période choisie · nombre seulement'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'cloturees_entite', 'fond' => 'bg-secondary text-white', 'titre' => 'Demandes clôturées de votre entité', 'valeur' => $i['cloturees_entite'], 'detail' => 'sur la période choisie · '.e($d['entite'])])
</div>

<div class="row">
    <div class="col-lg-7 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-secondary text-white">Entrées et sorties : 12 mois glissants (quantités, toute l’organisation)</div>
            <div class="card-body">
                @include('tableaux-de-bord.partials.graphique', ['libelle' => 'Entrées et sorties sur douze mois', 'g' => \App\TableauxDeBord\GraphiqueSvg::construire($d['graphique']['mois'], [
                    ['libelle' => 'Entrées', 'couleur' => '#198754', 'valeurs' => $d['graphique']['entrees'], 'forme' => 'courbe'],
                    ['libelle' => 'Sorties (SORTIE et REBUT)', 'couleur' => '#dc3545', 'valeurs' => $d['graphique']['sorties'], 'forme' => 'courbe'],
                ])])
            </div>
        </div>
    </div>
    <div class="col-lg-5 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-dark text-white">Articles les plus demandés (votre agence ou département)</div>
            <div class="card-body">
                <table class="table table-bordered">
                    <thead><tr><th>Article</th><th>Quantité totale demandée</th><th>Nombre de demandes</th></tr></thead>
                    <tbody>
                        @forelse ($d['top_articles'] as $a)
                            <tr><td>{{ $a['libelle'] }}</td><td>{{ $a['quantite'] }}</td><td>{{ $a['demandes'] }}</td></tr>
                        @empty
                            <tr><td colspan="3" class="text-center">Aucune demande sur la période</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-8 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-primary text-white">Derniers mouvements de stock</div>
            <div class="card-body">
                <table class="table table-bordered">
                    <thead><tr><th>Date</th><th>Type</th><th>Article</th><th>Quantité</th><th>Origine</th></tr></thead>
                    <tbody>
                        @forelse ($d['derniers_mouvements'] as $m)
                            <tr>
                                <td class="text-nowrap">{{ $m['date']->format('d/m/Y') }}</td>
                                <td><span class="badge {{ ['ENTREE' => 'bg-success', 'SORTIE' => 'bg-danger'][$m['type']] ?? 'bg-secondary' }}">{{ ['ENTREE' => 'Entrée', 'SORTIE' => 'Sortie', 'REBUT' => 'Rebut'][$m['type']] ?? $m['type'] }}</span></td>
                                <td>{{ $m['article'] }}</td>
                                <td>{{ $m['quantite'] }}</td>
                                <td>{{ $m['origine'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center">Aucun mouvement sur la période</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-4 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-secondary text-white">Consultations disponibles</div>
            <div class="card-body d-grid gap-2">
                @can('voir-etats') <a class="btn btn-outline-primary" href="{{ route('etats.index') }}">États</a> @endcan
                @can('voir-mouvements') <a class="btn btn-outline-primary" href="{{ route('mouvements.index') }}">Mouvements de stock</a> @endcan
                @can('voir-commandes') <a class="btn btn-outline-primary" href="{{ route('commandes.index') }}">Commandes réceptionnées</a> @endcan
                <a class="btn btn-outline-primary" href="{{ route('demandes.organisation') }}">Demandes de votre entité</a>
            </div>
        </div>
    </div>
</div>
