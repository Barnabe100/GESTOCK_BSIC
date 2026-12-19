@extends('includes.master')

@section('title', 'Journal d’audit')

@section('content')
    <div class="container-fluid mt-4">
        <h4 class="mb-1"><i class="fas fa-history me-2"></i>Journal d’audit</h4>
        <p class="text-muted">Lecture seule. Opérations sensibles tracées dans les journaux de chaque domaine, limitées aux domaines de votre rôle.</p>

        <form method="GET" action="{{ route('journal-audit.index') }}" class="row g-2 align-items-end mb-3">
            <div class="col-md-3">
                <label for="domaine" class="form-label mb-0">Domaine</label>
                <select id="domaine" name="domaine" class="form-select form-select-sm">
                    <option value="">Tous mes domaines</option>
                    @foreach ($domaines as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($filtres['domaine'] === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label for="du" class="form-label mb-0">Du</label>
                <input id="du" type="date" name="du" value="{{ $filtres['du'] }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label for="au" class="form-label mb-0">Au</label>
                <input id="au" type="date" name="au" value="{{ $filtres['au'] }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-2"><button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter me-1"></i>Filtrer</button></div>
        </form>

        <div class="card shadow-sm">
            <div class="card-body table-responsive">
                <p class="small text-muted mb-2">{{ $evenements->total() }} événement(s).</p>
                <table class="table table-sm table-bordered">
                    <thead class="table-primary"><tr><th>Date</th><th>Domaine</th><th>Objet</th><th>Action</th><th>Auteur</th><th>Détail</th></tr></thead>
                    <tbody>
                        @forelse ($evenements as $e)
                            <tr>
                                <td>@dateHeure($e['date'])</td>
                                <td>{{ $e['domaine'] }}</td>
                                <td>{{ $e['objet'] }}</td>
                                <td>{{ $e['action'] }}</td>
                                <td>{{ $e['auteur'] }}</td>
                                <td>{{ $e['detail'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted">Aucun événement sur la période.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                {{ $evenements->links() }}
            </div>
        </div>
    </div>
@endsection
