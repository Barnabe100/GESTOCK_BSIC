@extends('includes.master')

@section('title', 'Restaurations')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header d-flex align-items-center bg-primary text-white">
                <h5 class="mb-0 me-auto"><i class="fas fa-database" aria-hidden="true"></i> Restaurations</h5>
                @can('demander-restauration')
                    <a href="{{ route('sauvegardes.restaurations.create') }}" class="btn btn-light btn-sm"><i class="fas fa-plus" aria-hidden="true"></i> Demander une restauration</a>
                @endcan
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')

                <div class="alert alert-info small" role="note">
                    Une restauration crée toujours une <strong>base neuve</strong> nommée <code>gestok_restauration_…</code>, sur le même serveur :
                    la base en service n’est jamais modifiée et l’application continue de l’utiliser. La demande doit être approuvée par une
                    autre personne (rôle ApprobateurRestauration), puis le planificateur l’exécute et contrôle la base obtenue. Le basculement
                    éventuel vers la base restaurée est une opération manuelle documentée, hors de l’application.
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light">
                            <tr><th>Date</th><th>Base cible</th><th>Sauvegarde</th><th>Demandeur</th><th>Décision</th><th>Statut</th><th class="text-nowrap">Actions</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($demandes as $d)
                                <tr>
                                    <td class="text-nowrap">{{ $d->created_at->format('d-m-Y H:i') }}</td>
                                    <td><code>{{ $d->base_cible }}</code></td>
                                    <td class="text-nowrap">{{ $d->sauvegarde->terminee_le?->format('d-m-Y H:i') }}</td>
                                    <td>{{ trim(($d->demandeur?->prenom ?? '').' '.($d->demandeur?->name ?? '')) ?: '—' }}</td>
                                    <td>{{ $d->approbateur ? trim($d->approbateur->prenom.' '.$d->approbateur->name) : '—' }}</td>
                                    <td>@include('sauvegardes.partials.statut-restauration', ['objet' => $d])</td>
                                    <td class="text-nowrap">
                                        <a href="{{ route('sauvegardes.restaurations.show', $d) }}" class="btn btn-info btn-sm" title="Détail">
                                            <i class="fas fa-eye" aria-hidden="true"></i><span class="visually-hidden">Détail</span>
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-muted">Aucune demande de restauration.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $demandes->links() }}

                <h6 class="mt-4">Restaurations d’essai</h6>
                <p class="text-muted small">Les essais (commande <code>php artisan gestok:restauration:essai</code>) restaurent une sauvegarde
                    dans une base jetable <code>gestok_essai_…</code>, la contrôlent puis la suppriment.</p>
                @if ($essais->isEmpty())
                    <p class="text-muted">Aucun essai de restauration.</p>
                @else
                    @include('sauvegardes.restaurations.partials.executions', ['executions' => $essais])
                @endif
            </div>
        </div>
    </div>
@endsection
