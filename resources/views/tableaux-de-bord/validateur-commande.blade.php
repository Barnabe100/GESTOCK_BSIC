{{-- Tableau de bord du ValidateurCommande (H1 à H7) : aucun rejet, aucune réception, aucun seuil de délai. --}}
@php($i = $d['indicateurs'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Validation des commandes</h4>
        <small class="text-muted">Approuver les bons de commande soumis par le gestionnaire. La réception reste réservée au gestionnaire.</small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('commandes.index') }}">Ouvrir la liste des commandes</a></div>
</div>

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'a_valider', 'fond' => 'bg-warning text-dark', 'titre' => 'À valider', 'valeur' => $i['a_valider'], 'detail' => 'soumises (« Prête pour validation »), non validées, non archivées'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'validees_mois', 'fond' => 'bg-success text-white', 'titre' => 'Validées ce mois-ci', 'valeur' => $i['validees_mois'], 'detail' => e($i['mois'])])
    @if ($d['finances'])
        @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'montant', 'fond' => 'bg-dark text-white', 'titre' => 'Montant validé '.$d['finances']['annee'],
            'valeur' => number_format($d['finances']['total'], 0, ',', ' '), 'detail' => 'FCFA, année selon la date de validation · dont '.number_format($d['finances']['livre'], 0, ',', ' ').' livrés'])
    @endif
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'en_attente_reception', 'fond' => 'bg-info text-dark', 'titre' => 'Validées, en attente de réception', 'valeur' => $i['en_attente_reception'], 'detail' => 'information ; réception par le gestionnaire'])
</div>

<div class="row rangee">
    <div class="col-xl-6">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">Commandes à valider <small>(par ancienneté de soumission)</small></div>
            <div class="card-body">
                <table class="table table-bordered table-sm align-middle table-empilable">
                    <thead><tr><th>Bon de commande</th><th>Fournisseur</th>@if ($d['finances'])<th>Montant</th>@endif<th>Soumise par et le</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($d['a_valider'] as $c)
                            <tr>
                                <td data-label="Bon de commande" class="text-nowrap">{{ $c['numero'] }}</td>
                                <td data-label="Fournisseur"><span class="tronque" style="max-width:9rem" title="{{ $c['fournisseur'] }}">{{ $c['fournisseur'] }}</span></td>
                                @if ($d['finances'])<td data-label="Montant" class="text-nowrap">{{ number_format($c['montant'], 0, ',', ' ') }}</td>@endif
                                <td data-label="Soumise par et le">{{ $c['soumise_par'] }} · {{ $c['soumise_le']?->format('d/m/Y') ?? '—' }}
                                    @if ($c['soumise_par_moi']) <small class="text-muted">(vous : validation impossible)</small> @endif</td>
                                <td data-label=""><a class="btn btn-sm btn-outline-primary" href="{{ route('commandes.show', $c['ulid']) }}">Voir le détail</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center">Aucune commande à valider</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['a_valider'], 'affiches' => count($d['a_valider']), 'url' => route('commandes.index')])
                <small class="text-muted">Décision uniquement après consultation du détail. Aucun seuil de délai pour les commandes. La personne qui a soumis une commande ne peut pas la valider.</small>
            </div>
        </div>
    </div>
    <div class="col-xl-6">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Historique des décisions</div>
            <div class="card-body">
                <table class="table table-bordered table-sm align-middle table-empilable">
                    <thead><tr><th>Bon de commande et soumission</th><th>Validée par et le</th>@if ($d['finances'])<th>Montant</th>@endif<th>Réception</th></tr></thead>
                    <tbody>
                        @forelse ($d['historique'] as $c)
                            <tr>
                                <td data-label="Bon de commande"><a href="{{ route('commandes.show', $c['ulid']) }}">{{ $c['numero'] }}</a><br><small class="text-muted">soumise par {{ $c['soumise_par'] }} · {{ $c['soumise_le']?->format('d/m/Y') ?? '—' }}</small></td>
                                <td data-label="Validée par et le">{{ $c['validee_par'] }} · {{ $c['validee_le']?->format('d/m/Y') ?? '—' }}</td>
                                @if ($d['finances'])<td data-label="Montant" class="text-nowrap">{{ number_format($c['montant'], 0, ',', ' ') }}</td>@endif
                                <td data-label="Réception">
                                    @if ($c['recue'])
                                        <span class="badge bg-success">Reçue{{ $c['recue_le'] ? ' le '.$c['recue_le']->format('d/m/Y') : '' }}</span>
                                    @else
                                        <span class="badge bg-warning text-dark">En attente</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center">Aucune commande validée</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['historique'], 'affiches' => count($d['historique']), 'url' => route('commandes.index')])
                <small class="text-muted">Soumissions et validations enregistrées ; aucun mécanisme de rejet de commande.</small>
            </div>
        </div>
    </div>
</div>
