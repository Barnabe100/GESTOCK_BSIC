{{-- Tableau de bord du ValidateurCommande (H1 à H7) : aucun rejet, aucune réception, aucun seuil de délai. --}}
@php($i = $d['indicateurs'])

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">Validation des commandes</h4>
        <small class="text-muted">Approuver les bons de commande soumis par le gestionnaire. La réception reste réservée au gestionnaire.</small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('commandes.index') }}">Ouvrir la liste des commandes</a></div>
</div>

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'a_valider', 'fond' => 'bg-warning text-dark', 'titre' => 'À valider', 'valeur' => $i['a_valider'], 'detail' => 'soumises (« Prête pour validation »), non validées, non archivées'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'validees_mois', 'fond' => 'bg-success text-white', 'titre' => 'Validées ce mois-ci', 'valeur' => $i['validees_mois'], 'detail' => e($i['mois'])])
    @if ($d['finances'])
        @include('tableaux-de-bord.partials.kpi', ['cle' => 'montant', 'fond' => 'bg-dark text-white', 'titre' => 'Montant validé '.$d['finances']['annee'],
            'valeur' => number_format($d['finances']['total'], 0, ',', ' '), 'detail' => 'FCFA, année selon la date de validation · dont '.number_format($d['finances']['livre'], 0, ',', ' ').' livrés'])
    @endif
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'en_attente_reception', 'fond' => 'bg-info text-dark', 'titre' => 'Validées, en attente de réception', 'valeur' => $i['en_attente_reception'], 'detail' => 'information ; réception par le gestionnaire'])
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-primary text-white">Commandes à valider <small>(triées par ancienneté de soumission)</small></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-bordered align-middle">
                <thead><tr><th>Bon de commande</th><th>Fournisseur</th>@if ($d['finances'])<th>Montant</th>@endif<th>Soumise par</th><th>Soumise le</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($d['a_valider'] as $c)
                        <tr>
                            <td class="text-nowrap">{{ $c['numero'] }}</td>
                            <td>{{ $c['fournisseur'] }}</td>
                            @if ($d['finances'])<td class="text-nowrap">{{ number_format($c['montant'], 0, ',', ' ') }}</td>@endif
                            <td>{{ $c['soumise_par'] }} @if ($c['soumise_par_moi']) <small class="text-muted">(vous : validation impossible)</small> @endif</td>
                            <td class="text-nowrap">{{ $c['soumise_le']?->format('d/m/Y') ?? '—' }}</td>
                            <td><a class="btn btn-sm btn-outline-primary" href="{{ route('commandes.show', $c['ulid']) }}">Voir le détail</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center">Aucune commande à valider</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <small class="text-muted">Décision uniquement après consultation du détail. Aucun seuil d’alerte de délai pour les commandes. La personne qui a soumis une commande ne peut pas la valider (contrôle serveur à chaque validation).</small>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-secondary text-white">Historique des décisions</div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-bordered align-middle">
                <thead><tr><th>Bon de commande</th><th>Soumise par et le</th><th>Validée par et le</th>@if ($d['finances'])<th>Montant</th>@endif<th>Réception</th></tr></thead>
                <tbody>
                    @forelse ($d['historique'] as $c)
                        <tr>
                            <td class="text-nowrap"><a href="{{ route('commandes.show', $c['ulid']) }}">{{ $c['numero'] }}</a></td>
                            <td>{{ $c['soumise_par'] }} · {{ $c['soumise_le']?->format('d/m/Y') ?? '—' }}</td>
                            <td>{{ $c['validee_par'] }} · {{ $c['validee_le']?->format('d/m/Y') ?? '—' }}</td>
                            @if ($d['finances'])<td class="text-nowrap">{{ number_format($c['montant'], 0, ',', ' ') }}</td>@endif
                            <td>
                                @if ($c['recue'])
                                    <span class="badge bg-success">Reçue{{ $c['recue_le'] ? ' le '.$c['recue_le']->format('d/m/Y') : '' }}</span>
                                @else
                                    <span class="badge bg-warning text-dark">En attente</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center">Aucune commande validée</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <small class="text-muted">Soumissions et validations enregistrées ; aucun mécanisme de rejet de commande.</small>
    </div>
</div>
