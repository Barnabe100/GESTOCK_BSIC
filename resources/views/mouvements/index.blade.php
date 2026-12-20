@extends('includes.master')

@section('title', 'Mouvements de stock')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">

                <h5>

                    Historique des mouvements de stock

                </h5>

            </div>

            <div class="card-body">

                {{-- F-04 : filtres et pagination côté serveur. --}}
                <form method="GET" action="{{ route('mouvements.index') }}" class="row g-2 align-items-end mb-3">
                    <div class="col-md-4">
                        <label for="filtre-article" class="form-label mb-0">Article</label>
                        <select id="filtre-article" name="article_id" class="form-select form-select-sm" data-recherche>
                            <option value="">Tous les articles</option>
                            @foreach ($articles as $a)
                                <option value="{{ $a->id }}" @selected(($filtres['article_id'] ?? null) == $a->id)>{{ $a->libelle }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="filtre-type" class="form-label mb-0">Type</label>
                        <select id="filtre-type" name="type" class="form-select form-select-sm">
                            <option value="">Tous les types</option>
                            @foreach ($types as $code => $libelle)
                                <option value="{{ $code }}" @selected(($filtres['type'] ?? null) === $code)>{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="filtre-du" class="form-label mb-0">Du</label>
                        <input id="filtre-du" type="date" name="du" value="{{ $filtres['du'] ?? '' }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label for="filtre-au" class="form-label mb-0">Au</label>
                        <input id="filtre-au" type="date" name="au" value="{{ $filtres['au'] ?? '' }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filtrer</button>
                        <a href="{{ route('mouvements.index') }}" class="btn btn-outline-secondary btn-sm">Réinitialiser</a>
                    </div>
                </form>

                <p class="text-muted small mb-2">
                    {{ $mouvements->total() }} mouvement(s)@if ($mouvements->total() > 0) ; affichage de {{ $mouvements->firstItem() }} à {{ $mouvements->lastItem() }}@endif.
                </p>

                <div class="table-responsive">

                    <table class="table table-bordered table-hover">

                        <thead class="table-primary">

                            <tr>

                                <th>#</th>

                                <th>Date</th>

                                <th>Article</th>

                                <th>Type</th>

                                <th>Quantité</th>
                                {{-- <th>Stock disponible</th> --}}

                                <th>Utilisateur</th>

                                <th>Motif</th>

                            </tr>

                        </thead>

                        <tbody>

                            @forelse($mouvements as $mouvement)
                                <tr>

                                    <td>

                                        {{ $mouvements->firstItem() + $loop->index }}

                                    </td>

                                    <td>

                                        @dateJour($mouvement->date_mouvement)

                                    </td>

                                    <td>

                                        {{ $mouvement->article->libelle ?? '-' }}

                                    </td>


                                    <td>
                                        @if ($mouvement->type == 'ENTREE')
                                            <span class="badge bg-success">
                                                Entrée
                                            </span>
                                        @elseif($mouvement->type == 'SORTIE')
                                            <span class="badge bg-danger">
                                                Sortie
                                            </span>
                                        @elseif($mouvement->type == 'REBUT')
                                            <span class="badge bg-dark">
                                                Rebut
                                            </span>
                                        @elseif($mouvement->sens === '+')
                                            <span class="badge bg-info text-dark">
                                                Ajustement +
                                            </span>
                                        @elseif($mouvement->sens === '-')
                                            <span class="badge bg-warning text-dark">
                                                Ajustement −
                                            </span>
                                        @else
                                            <span class="badge bg-warning">
                                                Ajustement

                                            </span>
                                        @endif

                                    </td>

                                    <td>

                                        {{ $mouvement->quantite }}

                                    </td>

                                    {{-- <td>

                                        {{ $mouvement->article->stock_disponible }}

                                    </td> --}}

                                    <td>

                                        {{ $mouvement->user->prenom ?? '' }}

                                        {{ $mouvement->user->name ?? '' }}

                                    </td>

                                    <td>

                                        {{ $mouvement->motif }}

                                    </td>

                                </tr>

                            @empty

                                <tr>

                                    <td colspan="7" class="text-center">

                                        Aucun mouvement

                                    </td>

                                </tr>
                            @endforelse

                        </tbody>

                    </table>

                </div>

                {{ $mouvements->links() }}

            </div>

        </div>

    </div>

@endsection
