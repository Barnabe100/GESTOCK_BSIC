@extends('includes.master')

@section('title', 'Inventaires')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white flex-wrap gap-2">
                <h5 class="mb-0">Inventaires physiques</h5>
                @can('create', \App\Models\Inventaire::class)
                    <a href="{{ route('inventaires.create') }}" class="btn btn-light btn-sm"><i class="fas fa-plus"></i> Nouvel inventaire</a>
                @endcan
            </div>
            <div class="card-body">
                @php
                    $libellesOnglets = [
                        'en_cours' => ['En cours', 'bg-info text-dark'],
                        'a_valider' => ['À valider', 'bg-warning text-dark'],
                        'valides' => ['Validés', 'bg-success'],
                        'abandonnes' => ['Abandonnés', 'bg-dark'],
                    ];
                    $actif = $estValidateur && ! $estControleur && $onglets['a_valider']->isNotEmpty() ? 'a_valider'
                        : ($onglets['en_cours']->isNotEmpty() ? 'en_cours' : ($onglets['a_valider']->isNotEmpty() ? 'a_valider' : 'valides'));
                @endphp
                <ul class="nav nav-pills mb-3 flex-wrap" role="tablist">
                    @foreach ($libellesOnglets as $cle => [$libelle, $badge])
                        <li class="nav-item" role="presentation">
                            <button class="nav-link {{ $cle === $actif ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#onglet-{{ $cle }}" type="button">
                                {{ $libelle }} <span class="badge {{ $badge }} ms-1" data-compteur="{{ $cle }}">{{ $onglets[$cle]->count() }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
                <div class="tab-content">
                    @foreach ($libellesOnglets as $cle => [$libelle, $badge])
                        <div class="tab-pane fade {{ $cle === $actif ? 'show active' : '' }}" id="onglet-{{ $cle }}" role="tabpanel">
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped align-middle">
                                    <thead style="background-color: #c3c3ee;">
                                        <tr>
                                            <th>Référence</th><th>Type</th><th>Libellé</th><th>Période</th><th>Statut</th>
                                            <th class="text-end">Articles</th><th class="text-end">Comptés</th><th>Créé par</th><th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($onglets[$cle] as $inventaire)
                                            <tr>
                                                <td class="text-nowrap fw-semibold">{{ $inventaire->reference }}</td>
                                                <td>{{ $inventaire->libelleType() }}</td>
                                                <td>{{ $inventaire->libelle }}</td>
                                                <td class="text-nowrap">@dateJour($inventaire->date_debut) – @dateJour($inventaire->date_fin)</td>
                                                <td>@include('inventaires.partials.statut')</td>
                                                <td class="text-end">{{ $inventaire->lignes_count }}</td>
                                                <td class="text-end">{{ $inventaire->lignes_comptees_count }}</td>
                                                <td>{{ trim(($inventaire->createur->prenom ?? '').' '.($inventaire->createur->name ?? '')) }}</td>
                                                <td class="text-nowrap">
                                                    <a href="{{ route('inventaires.show', $inventaire) }}" class="btn btn-info btn-sm" title="Détail"><i class="fas fa-eye"></i></a>
                                                    @if ($inventaire->statut === \App\Models\Inventaire::EN_COMPTAGE)
                                                        @can('piloter', $inventaire)
                                                            <a href="{{ route('inventaires.comptage', $inventaire) }}" class="btn btn-primary btn-sm" title="Comptage"><i class="fas fa-clipboard-list"></i></a>
                                                        @endcan
                                                    @endif
                                                    @can('decider', $inventaire)
                                                        <a href="{{ route('inventaires.validation', $inventaire) }}" class="btn btn-success btn-sm" title="Examiner et décider"><i class="fas fa-check-double"></i></a>
                                                    @endcan
                                                </td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="9" class="text-muted">Aucun inventaire.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
@endsection
