{{-- D-01d : tableau de bord du ValidateurInventaire (nouvel espace, lecture seule). --}}
@php($i = $d['indicateurs'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Validation des inventaires</h4>
        <small class="text-muted">Inventaires soumis à examiner. Un inventaire auquel vous avez participé ne peut pas être décidé par vous.</small>
    </div>
    <div><a class="btn btn-primary" href="{{ route('inventaires.index') }}">Ouvrir le module Inventaire</a></div>
</div>

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-4', 'cle' => 'a_examiner', 'fond' => 'bg-warning text-dark', 'titre' => 'À examiner', 'valeur' => $i['a_examiner'], 'detail' => 'que vous pouvez décider'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-4', 'cle' => 'non_decidables', 'fond' => 'bg-secondary text-white', 'titre' => 'Non décidables par vous', 'valeur' => $i['non_decidables'], 'detail' => 'vous y avez participé'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-4', 'cle' => 'valides_mois', 'fond' => 'bg-success text-white', 'titre' => 'Validés ce mois-ci', 'valeur' => $i['valides_mois'], 'detail' => 'tous validateurs'])
</div>

<div class="card shadow-sm mt-3">
    <div class="card-header bg-primary text-white">Inventaires à examiner <small>(par ancienneté de soumission)</small></div>
    <div class="card-body table-responsive">
        <table class="table table-bordered table-sm align-middle mb-0">
            <thead><tr><th>Référence</th><th>Type</th><th>Articles</th><th>Soumis le</th><th></th></tr></thead>
            <tbody>
                @forelse ($d['a_examiner'] as $l)
                    <tr>
                        <td>{{ $l['reference'] }}</td><td>{{ $l['type'] }}</td><td>{{ $l['articles'] }}</td><td>@dateJour($l['soumis_le'])</td>
                        <td>
                            @if ($l['participe'])
                                <span class="badge bg-secondary">Participation : décision impossible</span>
                            @else
                                <a class="btn btn-sm btn-success" href="{{ route('inventaires.validation', $l['ulid']) }}">Examiner</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted">Aucun inventaire à examiner.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
