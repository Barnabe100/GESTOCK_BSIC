@extends('includes.master')

@section('title', 'Journal des sauvegardes')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="fas fa-database" aria-hidden="true"></i> Journal des sauvegardes et restaurations</h5>
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')

                <p class="text-muted small">Journal immuable : chaque opération (création, vérification, protection, suppression, purge,
                    inventaire, politique, restauration, alerte) y est enregistrée avec son auteur ou le processus technique.</p>

                <form method="GET" action="{{ route('sauvegardes.journal') }}" class="row g-2 mb-3">
                    <div class="col-md-4">
                        <label for="action" class="form-label">Opération</label>
                        <select id="action" name="action" class="form-select" onchange="this.form.submit()">
                            <option value="">Toutes</option>
                            @foreach (\App\Sauvegardes\JournalSauvegardes::LIBELLES as $code => $libelle)
                                <option value="{{ $code }}" @selected($action === $code)>{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </div>
                </form>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light">
                            <tr><th>Date</th><th>Opération</th><th>Objet</th><th>Auteur</th><th>Détails</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($entrees as $e)
                                <tr>
                                    <td class="text-nowrap">{{ $e->created_at->format('d-m-Y H:i:s') }}</td>
                                    <td>{{ $e->libelleAction() }}</td>
                                    <td><code class="small">{{ $e->objet_libelle }}</code></td>
                                    <td>{{ $e->auteur }}</td>
                                    <td class="small">{{ \App\Sauvegardes\JournalSauvegardes::resume($e->details) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted">Aucune opération enregistrée.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $entrees->links() }}
            </div>
        </div>
    </div>
@endsection
