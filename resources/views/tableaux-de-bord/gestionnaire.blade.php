{{-- Tableau de bord du Gestionnaire (C1 à C9, C-Q1, Q3, Q4) : six indicateurs opérationnels exactement. --}}
@php($i = $d['indicateurs'])

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">Pilotage des stocks et des demandes</h4>
        <small class="text-muted">Ce qui attend une action de votre part : éléments bloqués d’abord, puis en retard, puis par ancienneté.</small>
    </div>
    <div>
        <a class="btn btn-primary" href="{{ route('demandes.gestionnaire') }}">Demandes</a>
        <a class="btn btn-outline-primary" href="{{ route('commandes.index') }}">Commandes</a>
        <a class="btn btn-outline-primary" href="{{ route('mouvements.index') }}">Mouvements</a>
        <a class="btn btn-outline-primary" href="{{ route('etats.index') }}">États</a>
    </div>
</div>

@if ($d['retards'] > 0)
    <div class="alert alert-warning" data-alerte="retard">
        <strong>{{ $d['retards'] }} demande(s) attendent l’attribution des quantités depuis plus de {{ $d['seuil'] }} jours ouvrés.</strong>
        Délai compté depuis la validation du supérieur. Aucune alerte de délai pour les commandes.
    </div>
@endif

<div class="row" id="indicateurs-operationnels">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-md-4 col-xl-2', 'cle' => 'a_attribuer', 'fond' => 'bg-warning text-dark', 'titre' => 'Quantités à attribuer', 'valeur' => $i['a_attribuer'], 'detail' => 'demandes validées par le supérieur'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-md-4 col-xl-2', 'cle' => 'a_livrer', 'fond' => 'bg-primary text-white', 'titre' => 'Demandes à livrer', 'valeur' => $i['a_livrer'], 'detail' => 'dont <b>'.$i['bloquees'].' bloquée(s)</b> par le stock'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-md-4 col-xl-2', 'cle' => 'receptions', 'fond' => 'bg-info text-dark', 'titre' => 'Réceptions en attente', 'valeur' => $i['receptions'], 'detail' => 'livrées, non confirmées'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-md-4 col-xl-2', 'cle' => 'commandes_preparation', 'fond' => 'bg-secondary text-white', 'titre' => 'Commandes en préparation', 'valeur' => $i['commandes_preparation'], 'detail' => 'dont '.$i['commandes_pretes'].' prête(s) à soumettre'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-md-4 col-xl-2', 'cle' => 'commandes_a_receptionner', 'fond' => 'bg-success text-white', 'titre' => 'Commandes à réceptionner', 'valeur' => $i['commandes_a_receptionner'], 'detail' => 'validées, non livrées'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-md-4 col-xl-2', 'cle' => 'critiques', 'fond' => 'bg-danger text-white', 'titre' => 'Articles critiques', 'valeur' => $i['critiques'], 'detail' => 'dont '.$i['ruptures'].' en rupture · hors articles jamais paramétrés'])
</div>

@include('tableaux-de-bord.partials.finances', ['finances' => $d['finances']])

<div class="row">
    <div class="col-lg-7">
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-primary text-white">File de travail : demandes</div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead><tr><th>Priorité</th><th>Numéro</th><th>Origine</th><th>Étape</th><th>Attente</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse ($d['file_demandes'] as $l)
                                <tr>
                                    <td><span class="badge {{ ['Bloquée' => 'bg-danger', 'En retard' => 'bg-warning text-dark'][$l['priorite']] ?? 'bg-light text-dark' }}">{{ $l['priorite'] }}</span></td>
                                    <td class="text-nowrap">{{ $l['numero'] }}</td>
                                    <td>{{ $l['origine'] }}</td>
                                    <td>{{ $l['etape'] }}</td>
                                    <td>@include('tableaux-de-bord.partials.attente', ['jours' => $l['jours'], 'enRetard' => $l['priorite'] === 'En retard'])</td>
                                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('demandes.show', $l['ulid']) }}">Voir</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center">Aucune demande à traiter</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <small class="text-muted">« Bloquée » : une quantité accordée dépasse le stock disponible actuel. Livraison intégrale uniquement, depuis l’écran des demandes.</small>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-primary text-white">File de travail : commandes</div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead><tr><th>Numéro</th><th>Origine</th><th>Étape</th><th>Depuis le</th><th>Action</th></tr></thead>
                        <tbody>
                            @forelse ($d['file_commandes'] as $c)
                                <tr>
                                    <td class="text-nowrap">{{ $c['numero'] }}</td>
                                    <td>Fournisseur : {{ $c['origine'] }}</td>
                                    <td>{{ $c['etape'] }}</td>
                                    <td class="text-nowrap">{{ $c['depuis']->format('d/m/Y') }}</td>
                                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('commandes.show', $c['ulid']) }}">{{ $c['action'] }}</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center">Aucune commande à traiter</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <small class="text-muted">Classement par ancienneté ; aucun seuil d’alerte de délai pour les commandes.</small>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-secondary text-white">Entrées et sorties : 6 derniers mois glissants (quantités)</div>
            <div class="card-body">
                @include('tableaux-de-bord.partials.graphique', ['libelle' => 'Entrées et sorties sur six mois', 'g' => \App\TableauxDeBord\GraphiqueSvg::construire($d['graphique']['mois'], [
                    ['libelle' => 'Entrées (réceptions)', 'couleur' => '#198754', 'valeurs' => $d['graphique']['entrees']],
                    ['libelle' => 'Sorties (livraisons et rebuts)', 'couleur' => '#dc3545', 'valeurs' => $d['graphique']['sorties']],
                ])])
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-danger text-white">Alertes de stock</div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-bordered table-sm">
                    <thead><tr><th>Article</th><th>Disponible</th><th>Seuil</th><th>Accordé non livré</th></tr></thead>
                    <tbody>
                        @forelse ($d['alertes_stock'] as $a)
                            <tr class="{{ $a['rupture'] ? 'table-danger' : '' }}">
                                <td>{{ $a['libelle'] }}</td>
                                <td>{{ $a['disponible'] }}</td>
                                <td>{{ $a['seuil'] }}</td>
                                <td>{{ $a['accorde_non_livre'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center">Aucun article critique</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                <small class="text-muted">Articles actifs déjà paramétrés, stock au plus égal au seuil.</small>
                {{-- Q3 : compteur distinct, hors des six indicateurs opérationnels. --}}
                <div class="mt-2" id="articles-a-parametrer">
                    <strong>Articles à paramétrer : {{ $d['a_parametrer'] }}</strong>
                    <small class="text-muted">(jamais paramétrés, exclus du stock critique)</small>
                    @can('gerer-stock') · <a href="{{ route('articles.index') }}">voir</a> @endcan
                </div>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-secondary text-white">Activité récente</div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-bordered table-sm mb-0">
                    <thead><tr><th>Date</th><th>Référence</th><th>Événement</th><th>Auteur</th></tr></thead>
                    <tbody>
                        @forelse ($d['activite'] as $a)
                            <tr>
                                <td class="text-nowrap">{{ $a['date']->format('d/m H:i') }}</td>
                                <td class="text-nowrap">{{ $a['numero'] ?? '—' }}</td>
                                <td>{{ $a['libelle'] }}</td>
                                <td>{{ $a['auteur'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center">Aucune activité</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
            </div>
        </div>
    </div>
</div>
