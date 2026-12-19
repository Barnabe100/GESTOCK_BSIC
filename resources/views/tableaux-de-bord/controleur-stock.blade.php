{{-- D-01d : tableau de bord du ControleurStock (nouvel espace, lecture seule). --}}
@php($i = $d['indicateurs'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Inventaires physiques</h4>
        <small class="text-muted">Inventaires en cours, rejetés à reprendre et derniers inventaires validés.</small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('inventaires.index') }}">Ouvrir le module Inventaire</a></div>
</div>

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'brouillons', 'fond' => 'bg-secondary text-white', 'titre' => 'Brouillons', 'valeur' => $i['brouillons'], 'detail' => 'comptage non démarré'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'en_comptage', 'fond' => 'bg-info text-dark', 'titre' => 'En comptage', 'valeur' => $i['en_comptage'], 'detail' => 'saisies en cours'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'rejetes', 'fond' => 'bg-danger text-white', 'titre' => 'Rejetés', 'valeur' => $i['rejetes'], 'detail' => 'à reprendre'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'a_valider', 'fond' => 'bg-warning text-dark', 'titre' => 'À valider', 'valeur' => $i['a_valider'], 'detail' => 'soumis au ValidateurInventaire'])
</div>

<div class="card shadow-sm mt-3">
    <div class="card-header bg-primary text-white">Inventaires ouverts</div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-sm align-middle mb-0">
            <thead><tr><th>Référence</th><th>Type</th><th>Statut</th><th>Articles comptés</th><th>Fin de comptage</th><th></th></tr></thead>
            <tbody>
                @forelse ($d['ouverts'] as $o)
                    <tr>
                        <td>{{ $o['reference'] }}</td><td>{{ $o['type'] }}</td><td>{{ $o['statut'] }}</td>
                        <td>{{ $o['comptees'] }} / {{ $o['total'] }}</td><td>@dateJour($o['date_fin'])</td>
                        <td><a class="btn btn-sm btn-outline-primary" href="{{ route('inventaires.show', $o['ulid']) }}">Ouvrir</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted">Aucun inventaire ouvert.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($d['valides'] !== [])
    <div class="card shadow-sm mt-3">
        <div class="card-header bg-light">Derniers inventaires validés</div>
        <ul class="list-group list-group-flush">
            @foreach ($d['valides'] as $v)
                <li class="list-group-item"><a href="{{ route('inventaires.show', $v['ulid']) }}">{{ $v['reference'] }}</a> · validé le @dateJour($v['valide_le'])</li>
            @endforeach
        </ul>
    </div>
@endif
