@extends('includes.master')

@section('title', 'Liste des demandes')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">


            <!-- HEADER -->
            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                <h5 class="mb-0">Liste des demandes</h5>
                {{-- En-tête équilibré dans tous les cas (exports réservés, bouton « Ajouter »
                     conservé) : le corps de la liste reste dans la carte. --}}
                <div class="d-flex gap-2">
                    @if (auth()->user()->hasAnyRole(['SuperAdmin', 'Admin', 'Gestionnaire']) && !($estMesDemandes ?? false))
                        <!-- EXCEL -->
                        <a href="{{ route('demandes.export.excel') }}" class="btn btn-success btn-sm">
                            <i class="fas fa-file-excel"></i>
                            Excel
                        </a>

                        <!-- CSV -->
                        <a href="{{ route('demandes.export.csv') }}" class="btn btn-info btn-sm">
                            <i class="fas fa-file-csv"></i>
                            CSV
                        </a>
                    @endif

                    <a href="{{ route('demandes.create') }}" class="btn btn-light btn-sm">
                        + Ajouter
                    </a>
                </div>
            </div>

        <!-- BODY -->
        <div class="card-body">

            @include('demandes.partials.filtres_liste', ['route' => request()->routeIs('mes.demandes') ? route('mes.demandes') : route('demandes.index')])

            <div class="table-responsive">
                {{-- Point 3 : liste paginée et filtrée côté serveur (plus de DataTables). --}}
                <table class="table table-bordered table-striped">

                    <thead style="background-color: #c3c3ee;">
                        <tr>
                            <th>#</th>
                            <th>Objet</th>
                            <th>Date</th>
                            @if (!($estMesDemandes ?? false))
                                <th>Utilisateur</th>
                            @endif
                            <th>Validation</th>
                            <th>Livraison</th>
                            <th>Statut</th>
                            <th width="100px">Actions</th>
                        </tr>
                    </thead>

                    <tbody>
                        @foreach ($demandes as $key => $demande)
                            <tr>

                                <td>{{ $demandes->firstItem() + $key }}</td>

                                <td>{{ $demande->objet }}</td>

                                <td data-order="{{ $demande->date }}">@dateJour($demande->date)</td>

                                @if (!($estMesDemandes ?? false))
                                    <td>{{ ($demande->user->prenom ?? '') . ' ' . ($demande->user->name ?? '') }}</td>
                                @endif

                                <td>
                                    @if ($demande->validation_gestionnaire)
                                        <span class="badge bg-success">Validée</span>
                                    @else
                                        <span class="badge bg-warning">En attente</span>
                                    @endif
                                </td>

                                <td>
                                    @if ($demande->livraison)
                                        <span class="badge bg-success">Livrée</span>
                                    @else
                                        <span class="badge bg-danger">Non livrée</span>
                                    @endif
                                </td>

                                <td>

                                    @include('includes.statut-demande')

                                </td>

                                <td>
                                    {{-- @if ($demande->user_id == auth()->id() ||
    auth()->user()->hasAnyRole(['SuperAdmin', 'Gestionnaire']))
                                        <a href="{{ route('demandes.show', $demande) }}" title="Détail"
                                            class="btn btn-info btn-sm">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                    @endif --}}

                                    @if (auth()->user()->peutVoirDemande($demande))
                                        <a href="{{ route('demandes.show', $demande) }}" class="btn btn-info btn-sm"
                                            title="Détail">

                                            <i class="fas fa-eye"></i>

                                        </a>
                                    @endif
                                    {{-- N01 : modification réservée au propriétaire (DemandePolicy::update) --}}
                                    @if ($demande->user_id == auth()->id())
                                        @if (!$demande->validation_superieur)
                                            <a href="{{ route('demandes.edit', $demande) }}" title="Editer"
                                                class="btn btn-warning btn-sm">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                        @endif
                                    @endif

                                    @if (auth()->user()->hasRole('SuperAdmin') && ! $demande->estLivree())
                                        <form action="{{ route('demandes.destroy', $demande) }}" method="POST"
                                            style="display:inline-block">

                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="motif_archivage" value="">

                                            <button type="button" title="Archiver" class="btn btn-danger btn-sm"
                                                onclick="confirmArchivage(this.form)">
                                                <i class="fas fa-trash"></i>
                                            </button>

                                        </form>
                                    @endif

                                    @if (auth()->user()->hasAnyRole(['Gestionnaire', 'SuperAdmin']))
                                        @if (!$demande->validation_gestionnaire)
                                            <button class="btn btn-success btn-sm" data-bs-toggle="modal"
                                                data-bs-target="#validationModal{{ $demande->ulid }}" title="Valider">

                                                <i class="fas fa-check"></i>

                                            </button>
                                        @endif




                                        <div class="modal fade" id="validationModal{{ $demande->ulid }}" tabindex="-1">

                                            <div class="modal-dialog modal-lg">

                                                <div class="modal-content">

                                                    <div class="modal-header bg-success text-white">

                                                        <h5>

                                                            Validation gestionnaire

                                                        </h5>

                                                        <button class="btn-close" data-bs-dismiss="modal">

                                                        </button>

                                                    </div>

                                                    <form action="{{ route('demandes.valider', $demande) }}"
                                                        method="POST">

                                                        @csrf
                                                        @method('PUT')

                                                        <div class="modal-body">

                                                            <table class="table">

                                                                <thead>

                                                                    <tr>

                                                                        <th>

                                                                            Article

                                                                        </th>

                                                                        <th>

                                                                            Demandée

                                                                        </th>

                                                                        <th>

                                                                            Disponible

                                                                        </th>

                                                                        <th>

                                                                            Accordée

                                                                        </th>

                                                                    </tr>

                                                                </thead>

                                                                <tbody>

                                                                    @foreach ($demande->articles as $item)
                                                                        <tr>

                                                                            <td>

                                                                                {{ $item->article->libelle }}

                                                                            </td>

                                                                            <td>

                                                                                {{ $item->quantite }}

                                                                            </td>

                                                                            <td>

                                                                                {{ $item->article->stock_disponible }}

                                                                            </td>

                                                                            <td>

                                                                                <input type="number"
                                                                                    name="quantite_accordee[{{ $item->article->id }}]"
                                                                                    class="form-control" min="0"
                                                                                    max="{{ min($item->quantite, max($item->article->stock_disponible, $item->quantite_accordee ?? 0)) }}"
                                                                                    value="{{ $item->quantite_accordee ?? min($item->quantite, $item->article->stock_disponible) }}">

                                                                            </td>

                                                                        </tr>
                                                                    @endforeach

                                                                </tbody>

                                                            </table>
                                                            @if ($demande->articles->whereNotNull('quantite_accordee')->isNotEmpty())
                                                            <div class="mb-3">
                                                                <label>Motif de la modification des quantités déjà accordées</label>
                                                                <textarea name="motif_modification" class="form-control" rows="3" maxlength="1000"
                                                                    placeholder="Obligatoire si une quantité déjà accordée est modifiée"></textarea>
                                                            </div>
                                                            @endif

                                                        </div>

                                                        <div class="modal-footer">

                                                            <button type="button" class="btn btn-secondary"
                                                                data-bs-dismiss="modal">

                                                                Annuler

                                                            </button>

                                                            <button type="submit" class="btn btn-success">

                                                                Valider

                                                            </button>

                                                        </div>

                                                    </form>

                                                </div>

                                            </div>

                                        </div>
                                        {{-- Fin validation demande --}}

                                        {{-- Rejet demande --}}

                                        @if (!$demande->validation_gestionnaire && $demande->statut == 'En attente gestionnaire')
                                            <button class="btn btn-danger btn-sm" data-bs-toggle="modal"
                                                data-bs-target="#rejetModal{{ $demande->ulid }}">

                                                <i class="fas fa-times"></i>

                                            </button>
                                        @endif
                                        <!-- Modal rejet -->

                                        <div class="modal fade" id="rejetModal{{ $demande->ulid }}" tabindex="-1"
                                            aria-hidden="true">

                                            <div class="modal-dialog">

                                                <div class="modal-content">

                                                    <div class="modal-header bg-danger text-white">

                                                        <h5 class="modal-title">

                                                            Motif du rejet

                                                        </h5>

                                                        <button type="button" class="btn-close" data-bs-dismiss="modal">

                                                        </button>

                                                    </div>

                                                    <form
                                                        action="{{ route('demandes.rejeter.gestionnaire', $demande) }}"
                                                        method="POST">

                                                        @csrf
                                                        @method('PUT')

                                                        <div class="modal-body">

                                                            <label>

                                                                Veuillez renseigner le motif :

                                                            </label>

                                                            <textarea name="commentaire" class="form-control" rows="4" maxlength="1000" required></textarea>

                                                        </div>

                                                        <div class="modal-footer">

                                                            <button type="button" class="btn btn-secondary"
                                                                data-bs-dismiss="modal">

                                                                Annuler

                                                            </button>

                                                            <button class="btn btn-danger">

                                                                Confirmer

                                                            </button>

                                                        </div>

                                                    </form>

                                                </div>

                                            </div>

                                        </div>





                                        @if ($demande->validation_finale && !$demande->livraison)
                                            <form action="{{ route('demandes.livrer', $demande) }}" method="POST"
                                                style="display:inline-block">
                                                @csrf

                                                <button type="button" title="Livrer" class="btn btn-success btn-sm"
                                                    onclick="confirmAction(this.form, 'Confirmer la livraison de cette demande ?')">
                                                    <i class="fas fa-truck"></i>
                                                </button>
                                            </form>
                                        @endif
                                    @endif

                                    @if (
                                        ($estMesDemandes ?? false) &&
                                            $demande->user_id == auth()->id() &&
                                            $demande->statut == 'En attente accord demandeur')
                                        <form action="{{ route('demandes.valider.demandeur', $demande) }}"
                                            method="POST" class="d-inline">

                                            @csrf
                                            @method('PUT')

                                            <button class="btn btn-success btn-sm" title="Accepter">

                                                <i class="fas fa-check-circle"></i>

                                            </button>

                                        </form>
                                    @endif

                                    {{-- confirmation demande recepteur --}}
                                    {{-- @if ($demande->statut == 'En attente réception demandeur' && $demande->user_id == auth()->id())
                                        <button class="btn btn-success btn-sm" data-bs-toggle="modal"
                                            data-bs-target="#receptionModal{{ $demande->ulid }}"
                                            title="Confirmer réception">

                                            <i class="fas fa-check-circle"></i>


                                        </button>
                                    @endif --}}

                                    @if (auth()->user()->peutConfirmerReception($demande))
                                        <button class="btn btn-success btn-sm" data-bs-toggle="modal"
                                            data-bs-target="#receptionModal{{ $demande->ulid }}"
                                            title="Confirmer réception">

                                            <i class="fas fa-check-circle"></i>

                                        </button>
                                    @endif

                                    <div class="modal fade" id="receptionModal{{ $demande->ulid }}">

                                        <div class="modal-dialog">

                                            <div class="modal-content">

                                                <div class="modal-header bg-success text-white">

                                                    <h5>

                                                        Retour réception

                                                    </h5>

                                                </div>


                                                <form action="{{ route('demandes.confirmer.reception', $demande) }}"
                                                    method="POST">

                                                    @csrf

                                                    @method('PUT')


                                                    <div class="modal-body">

                                                        <label>

                                                            Votre retour :

                                                        </label>

                                                        <textarea name="commentaire" class="form-control" rows="4" required
                                                            placeholder="Bien reçu conforme / Quantité insuffisante / Article manquant...">

</textarea>

                                                    </div>


                                                    <div class="modal-footer">

                                                        <button type="button" class="btn btn-secondary"
                                                            data-bs-dismiss="modal">

                                                            Annuler

                                                        </button>


                                                        <button type="submit" class="btn btn-success">

                                                            Envoyer

                                                        </button>

                                                    </div>

                                                </form>

                                            </div>

                                        </div>

                                    </div>

                                </td>

                            </tr>
                        @endforeach
                    </tbody>

                </table>
            </div>

            <div class="d-flex justify-content-between align-items-center mt-2" data-pagination="demandes">
                <small class="text-muted">{{ $demandes->total() }} demande(s)@if ($demandes->total() > 0) — {{ $demandes->firstItem() }} à {{ $demandes->lastItem() }}@endif</small>
                {{ $demandes->links() }}
            </div>

        </div>

    </div>

    </div>

@endsection
