@extends('includes.master')

@section('title', 'Politiques de sauvegarde')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header d-flex align-items-center bg-primary text-white">
                <h5 class="mb-0 me-auto"><i class="fas fa-database" aria-hidden="true"></i> Politiques et rétention</h5>
                @can('gerer-politiques-sauvegarde')
                    <a href="{{ route('sauvegardes.politiques.create') }}" class="btn btn-light btn-sm"><i class="fas fa-plus" aria-hidden="true"></i> Ajouter une politique</a>
                @endcan
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')
                <x-formulaire.erreurs />

                <p class="text-muted small">
                    Une politique planifie des sauvegardes automatiques (exécutées par le planificateur de Laravel) et fixe leur conservation :
                    la plus récente de chaque jour, semaine et mois est gardée dans la limite des nombres indiqués. La purge ne supprime jamais
                    une sauvegarde protégée, utilisée par une restauration, ni en dessous du nombre minimal de sauvegardes vérifiées.
                </p>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light">
                            <tr><th>Nom</th><th>Planification</th><th>Conservation</th><th>Prochaine exécution</th><th>Dernière</th><th>Sauvegardes</th><th>Statut</th><th class="text-nowrap">Actions</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($politiques as $p)
                                <tr class="{{ $p->active ? '' : 'text-muted' }}">
                                    <td>{{ $p->nom }}</td>
                                    <td>{{ $p->resumeFrequence() }}</td>
                                    <td class="small">{{ $p->conserver_quotidiennes }} quotidienne(s), {{ $p->conserver_hebdomadaires }} hebdomadaire(s), {{ $p->conserver_mensuelles }} mensuelle(s)
                                        @if ($p->duree_max_jours)<br>au plus {{ $p->duree_max_jours }} jours @endif</td>
                                    <td class="text-nowrap">{{ $p->prochaine_execution_le?->format('d-m-Y H:i') ?? '—' }}</td>
                                    <td class="text-nowrap">{{ $p->derniere_execution_le?->format('d-m-Y H:i') ?? '—' }}</td>
                                    <td class="text-end">{{ $p->sauvegardes_count }}</td>
                                    <td>{!! $p->active ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' !!}</td>
                                    <td class="text-nowrap">
                                        @can('gerer-politiques-sauvegarde')
                                            <a href="{{ route('sauvegardes.politiques.edit', $p) }}" class="btn btn-warning btn-sm" title="Modifier">
                                                <i class="fas fa-edit" aria-hidden="true"></i><span class="visually-hidden">Modifier</span>
                                            </a>
                                        @endcan
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="8" class="text-center text-muted">Aucune politique : aucune sauvegarde automatique n’est planifiée.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <x-formulaire.section titre="Réglages généraux" icone="fa-sliders-h" class="mt-4">
                    <form method="POST" action="{{ route('sauvegardes.parametres.update') }}" data-envoi-unique>
                        @csrf
                        @method('PUT')
                        @php $lecture = auth()->user()->cannot('gerer-politiques-sauvegarde'); @endphp
                        <div class="row">
                            <x-formulaire.champ nom="minimum_verifiees" id="minimum_verifiees" label="Nombre minimal de sauvegardes vérifiées" requis col="col-md-3"
                                aide="Jamais de purge ni de suppression en dessous.">
                                <input type="number" id="minimum_verifiees" name="minimum_verifiees" min="1" max="100" required @disabled($lecture)
                                    class="form-control @error('minimum_verifiees') is-invalid @enderror" value="{{ old('minimum_verifiees', $parametres->minimum_verifiees) }}">
                            </x-formulaire.champ>
                            <x-formulaire.champ nom="conservation_manuelles_jours" id="conservation_manuelles_jours" label="Conservation des sauvegardes manuelles (jours)" requis col="col-md-3"
                                aide="Hors sauvegardes protégées.">
                                <input type="number" id="conservation_manuelles_jours" name="conservation_manuelles_jours" min="1" max="3650" required @disabled($lecture)
                                    class="form-control @error('conservation_manuelles_jours') is-invalid @enderror" value="{{ old('conservation_manuelles_jours', $parametres->conservation_manuelles_jours) }}">
                            </x-formulaire.champ>
                            <x-formulaire.champ nom="seuil_alerte_pourcent" id="seuil_alerte_pourcent" label="Alerte d’espace disque (% libre)" requis col="col-md-3">
                                <input type="number" id="seuil_alerte_pourcent" name="seuil_alerte_pourcent" min="1" max="90" required @disabled($lecture)
                                    class="form-control @error('seuil_alerte_pourcent') is-invalid @enderror" value="{{ old('seuil_alerte_pourcent', $parametres->seuil_alerte_pourcent) }}">
                            </x-formulaire.champ>
                            <x-formulaire.champ nom="seuil_alerte_mo" id="seuil_alerte_mo" label="Alerte d’espace disque (Mo libres)" requis col="col-md-3"
                                aide="Sous ce seuil, aucune sauvegarde n’est lancée.">
                                <input type="number" id="seuil_alerte_mo" name="seuil_alerte_mo" min="100" max="10000000" required @disabled($lecture)
                                    class="form-control @error('seuil_alerte_mo') is-invalid @enderror" value="{{ old('seuil_alerte_mo', $parametres->seuil_alerte_mo) }}">
                            </x-formulaire.champ>
                        </div>
                        @unless ($lecture)
                            <button type="submit" class="btn btn-success"><i class="fas fa-save" aria-hidden="true"></i> Enregistrer les réglages</button>
                        @endunless
                    </form>
                </x-formulaire.section>
            </div>
        </div>
    </div>
@endsection
