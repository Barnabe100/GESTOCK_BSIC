@extends('includes.master')

@section('title', 'Historique des sauvegardes')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="fas fa-database" aria-hidden="true"></i> Historique des sauvegardes</h5>
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')

                <form method="GET" action="{{ route('sauvegardes.historique') }}" class="row g-2 mb-3">
                    <div class="col-md-3">
                        <label for="statut" class="form-label">Statut</label>
                        <select id="statut" name="statut" class="form-select">
                            <option value="">Tous</option>
                            @foreach (\App\Models\Sauvegarde::LIBELLES_STATUTS as $code => $libelle)
                                <option value="{{ $code }}" @selected(($filtres['statut'] ?? '') === $code)>{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="type" class="form-label">Type</label>
                        <select id="type" name="type" class="form-select">
                            <option value="">Tous</option>
                            <option value="manuelle" @selected(($filtres['type'] ?? '') === 'manuelle')>Manuelle</option>
                            <option value="automatique" @selected(($filtres['type'] ?? '') === 'automatique')>Automatique</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-filter" aria-hidden="true"></i> Filtrer</button>
                    </div>
                </form>

                @include('sauvegardes.partials.tableau', ['sauvegardes' => $sauvegardes])
                {{ $sauvegardes->links() }}
            </div>
        </div>
    </div>
@endsection
