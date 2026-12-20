@extends('includes.master')

@section('title', 'Accès au journal d’audit')

{{-- Vue d'ensemble de l'accès au journal d'audit : rôles qui portent la permission
     (configuration) et utilisateurs ayant une attribution individuelle. --}}
@section('content')
    <div class="container-fluid mt-4">
        <h4 class="mb-3"><i class="fas fa-clipboard-list me-2"></i>Accès au journal d’audit</h4>

        <div class="row g-3">
            <div class="col-lg-4">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-light"><h5 class="mb-0">Accès par rôle</h5></div>
                    <div class="card-body">
                        @forelse ($rolesAutorises as $role)
                            <span class="badge bg-primary me-1 mb-1" data-role-autorise="{{ $role }}">{{ $role }}</span>
                        @empty
                            <p class="text-muted mb-0">Aucun rôle ne porte la permission.</p>
                        @endforelse
                        <p class="form-text mt-3 mb-0">
                            Permission « consulter-journal-audit » héritée par tous les titulaires de ces rôles.
                            Elle se modifie par la configuration des rôles (RolesAndPermissionsSeeder).
                        </p>
                    </div>
                </div>
            </div>

            <div class="col-lg-8">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-light"><h5 class="mb-0">Accès individuels</h5></div>
                    <div class="card-body">
                        @if ($individuels->isEmpty())
                            <p class="text-muted mb-0">Aucun accès individuel accordé.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Utilisateur</th>
                                            <th>Rôles</th>
                                            <th>Accès aussi hérité d’un rôle</th>
                                            <th width="140">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($individuels as $u)
                                            @php($etat = \App\Autorisation\AccesJournalAudit::etat($u))
                                            <tr data-individuel="{{ $u->id }}">
                                                <td>{{ $u->name }} {{ $u->prenom }}<br><small class="text-muted">{{ $u->email }}</small></td>
                                                <td>{{ $u->roles->pluck('name')->implode(', ') ?: '—' }}</td>
                                                <td>{{ $etat['roles'] !== [] ? 'Oui (' . implode(', ', $etat['roles']) . ')' : 'Non' }}</td>
                                                <td>
                                                    @can('gererAccesJournalAudit', $u)
                                                        <form method="POST" action="{{ route('users.acces-journal-audit.retirer', $u) }}"
                                                            onsubmit="return confirm('Retirer l’accès individuel au journal d’audit ?');">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-outline-danger btn-sm">Retirer</button>
                                                        </form>
                                                    @endcan
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                        <p class="form-text mt-3 mb-0">
                            Pour accorder un accès individuel, ouvrez la fiche de l’utilisateur (Utilisateurs › Modifier).
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
