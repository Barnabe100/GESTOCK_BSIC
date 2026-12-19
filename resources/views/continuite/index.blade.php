@extends('includes.master')

@section('title', 'Continuité des opérations')

@section('content')
    <div class="container-fluid mt-4">
        <h4 class="mb-3"><i class="fas fa-shield-alt me-2"></i>Continuité des opérations</h4>
        <p class="text-muted">
            Rôles de décision sans titulaire ou à titulaire unique, et dossiers bloqués parce que la seule personne habilitée
            en est l’auteur. Le dernier titulaire actif d’un rôle de décision ne peut être ni retiré, ni désactivé, ni bloqué.
        </p>

        <div class="card shadow-sm mb-3">
            <div class="card-header bg-primary text-white"><h5 class="mb-0">Alertes ({{ count($alertes) }})</h5></div>
            <div class="card-body">
                @forelse ($alertes as $alerte)
                    <div class="alert {{ $alerte['niveau'] === 'critique' ? 'alert-danger' : 'alert-warning' }} py-2 mb-2" data-alerte="{{ $alerte['code'] }}">
                        <strong>{{ $alerte['niveau'] === 'critique' ? 'Critique' : 'Attention' }} :</strong> {{ $alerte['message'] }}
                    </div>
                @empty
                    <p class="mb-0 text-success"><i class="fas fa-check-circle me-1"></i>Aucune alerte : chaque rôle de décision a plusieurs titulaires actifs et aucun dossier n’est bloqué.</p>
                @endforelse
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-header bg-light"><h6 class="mb-0">Titulaires actifs par rôle de décision</h6></div>
            <div class="card-body table-responsive">
                <table class="table table-sm table-bordered mb-0">
                    <thead><tr><th>Rôle</th><th>Titulaires actifs</th><th>Nombre</th></tr></thead>
                    <tbody>
                        @foreach ($titulaires as $role => $comptes)
                            <tr>
                                <td>{{ $role }}</td>
                                <td>{{ $comptes->map(fn ($u) => trim($u->prenom.' '.$u->name))->implode(', ') ?: '—' }}</td>
                                <td>{{ $comptes->count() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
