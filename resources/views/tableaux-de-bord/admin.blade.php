{{-- Tableau de bord de l'Admin (E1 à E8, Q2, P-ADM) : comptes, remplacements, organisation seulement. --}}
@php($c = $d['comptes'])
@php($s = $d['structure'])

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">Administration des comptes et de l’organisation</h4>
        <small class="text-muted">Comptes, remplacements temporaires, agences, départements, services.</small>
    </div>
    <div>
        @can('gerer-utilisateurs')
            <a class="btn btn-primary" href="{{ route('users.create') }}">Créer un utilisateur</a>
            <a class="btn btn-outline-primary" href="{{ route('users.import.form') }}">Importer des comptes</a>
        @endcan
    </div>
</div>

@include('tableaux-de-bord.partials.remplacements', ['remplacements' => $d['remplacements']])

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'actifs', 'fond' => 'bg-success text-white', 'titre' => 'Comptes actifs', 'valeur' => $c['actifs'], 'detail' => 'non désactivés et non bloqués'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'bloques', 'fond' => 'bg-danger text-white', 'titre' => 'Comptes bloqués', 'valeur' => $c['bloques'], 'detail' => 'accès suspendu'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'desactives', 'fond' => 'bg-secondary text-white', 'titre' => 'Comptes désactivés', 'valeur' => $c['desactives'], 'detail' => 'conservés pour l’historique'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'remplacements', 'fond' => 'bg-info text-dark', 'titre' => 'Remplacements en vigueur', 'valeur' => $d['remplacements']['en_vigueur'],
        'detail' => 'dont '.count($d['remplacements']['expirant']).' expirant sous '.$d['remplacements']['jours_alerte'].' jours'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'structure', 'fond' => 'bg-primary text-white', 'titre' => 'Structure', 'valeur' => $s['agences'].' · '.$s['departements'].' · '.$s['services'], 'detail' => 'agences · départements · services'])
</div>

<div class="row">
    <div class="col-lg-8 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-primary text-white">Dernières actions d’administration</div>
            <div class="card-body">
                <table class="table table-bordered">
                    <thead><tr><th>Date</th><th>Action</th><th>Compte ou entité</th><th>Par</th></tr></thead>
                    <tbody>
                        @forelse ($d['actions'] as $a)
                            <tr>
                                <td class="text-nowrap">{{ $a['date']->format('d/m/Y') }}</td>
                                <td>{{ $a['action'] }}</td>
                                <td>{{ $a['cible'] }}</td>
                                <td>{{ $a['par'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center">Aucune action tracée</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <small class="text-muted">Uniquement les données tracées : rôles, remplacements (désignation, révocation), désactivations. Les blocages ne sont pas tracés.</small>
            </div>
        </div>
    </div>
    <div class="col-lg-4 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-dark text-white">Raccourcis</div>
            <div class="card-body d-grid gap-2">
                @can('gerer-utilisateurs')
                    <a class="btn btn-outline-primary" href="{{ route('users.index') }}">Utilisateurs</a>
                    <a class="btn btn-outline-primary" href="{{ route('interims.index') }}">Remplaçants temporaires</a>
                @endcan
                @can('gerer-agence') <a class="btn btn-outline-primary" href="{{ route('agences.index') }}">Agences</a> @endcan
                @can('gerer-departement') <a class="btn btn-outline-primary" href="{{ route('departements.index') }}">Départements</a> @endcan
                @can('gerer-service') <a class="btn btn-outline-primary" href="{{ route('services.index') }}">Services</a> @endcan
            </div>
        </div>
    </div>
</div>
