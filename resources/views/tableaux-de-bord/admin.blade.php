{{-- Tableau de bord de l'Admin (E1 à E8, Q2, P-ADM) : comptes, remplacements, organisation seulement. --}}
@php($c = $d['comptes'])
@php($s = $d['structure'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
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
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl', 'cle' => 'actifs', 'fond' => 'bg-success text-white', 'titre' => 'Comptes actifs', 'valeur' => $c['actifs'], 'detail' => 'non désactivés et non bloqués'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl', 'cle' => 'bloques', 'fond' => 'bg-danger text-white', 'titre' => 'Comptes bloqués', 'valeur' => $c['bloques'], 'detail' => 'accès suspendu'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl', 'cle' => 'desactives', 'fond' => 'bg-secondary text-white', 'titre' => 'Comptes désactivés', 'valeur' => $c['desactives'], 'detail' => 'conservés pour l’historique'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-6 col-xl', 'cle' => 'remplacements', 'fond' => 'bg-info text-dark', 'titre' => 'Remplacements en vigueur', 'valeur' => $d['remplacements']['en_vigueur'],
        'detail' => 'dont '.($d['remplacements']['expirant_total'] ?? count($d['remplacements']['expirant'])).' expirant sous '.$d['remplacements']['jours_alerte'].' jours'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-12 col-lg-6 col-xl', 'cle' => 'structure', 'fond' => 'bg-primary text-white', 'titre' => 'Structure', 'valeur' => $s['agences'].' · '.$s['departements'].' · '.$s['services'], 'detail' => 'agences · départements · services'])
</div>

<div class="row rangee">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">Dernières actions d’administration</div>
            <div class="card-body">
                <table class="table table-bordered table-sm table-empilable">
                    <thead><tr><th>Date</th><th>Action</th><th>Compte ou entité</th><th>Par</th></tr></thead>
                    <tbody>
                        @forelse ($d['actions'] as $a)
                            <tr>
                                <td data-label="Date" class="text-nowrap">{{ $a['date']->format('d/m/Y') }}</td>
                                <td data-label="Action"><span class="tronque" title="{{ $a['action'] }}">{{ $a['action'] }}</span></td>
                                <td data-label="Compte ou entité"><span class="tronque" title="{{ $a['cible'] }}">{{ $a['cible'] }}</span></td>
                                <td data-label="Par">{{ $a['par'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center">Aucune action tracée</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['actions'], 'affiches' => count($d['actions']), 'url' => route('users.index')])
                <small class="text-muted">Uniquement les données tracées : rôles, remplacements (désignation, révocation), désactivations. Les blocages ne sont pas tracés.</small>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white">Raccourcis</div>
            <div class="card-body">
                <div class="row row-cols-2 g-2">
                    @can('gerer-utilisateurs')
                        <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('users.index') }}">Utilisateurs</a></div>
                        <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('interims.index') }}">Remplaçants</a></div>
                    @endcan
                    @can('gerer-agence') <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('agences.index') }}">Agences</a></div> @endcan
                    @can('gerer-departement') <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('departements.index') }}">Départements</a></div> @endcan
                    @can('gerer-service') <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('services.index') }}">Services</a></div> @endcan
                </div>
            </div>
        </div>
    </div>
</div>
