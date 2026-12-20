@extends('includes.master')

@section('title', 'Détail demande')

@section('content')

    <div class="container-fluid mt-4">

        <!-- 🔹 INFOS DEMANDE -->
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white d-flex justify-content-between">
                {{-- D16 : référence métier lisible, jamais l'identifiant interne. --}}
                <h5>Détail demande {{ $demande->numero }}</h5>

                @if ($demande->user_id == auth()->id())
                    <a href="{{ route('mes.demandes') }}" class="btn btn-light btn-sm">
                        Retour
                    </a>
                @endif
            </div>

            <div class="card-body">

                <div class="row">

                    <div class="col-md-6 mb-3">
                        <label>Objet</label>
                        <div class="form-control bg-light">
                            {{ $demande->objet }}
                        </div>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label>Date</label>
                        <div class="form-control bg-light">
                            @dateJour($demande->date)
                        </div>
                    </div>

                </div>

                <div class="row">

                    <div class="col-md-6 mb-3">
                        <label>Utilisateur</label>
                        <div class="form-control bg-light">
                            {{ $demande->user->name }} {{ $demande->user->prenom }}
                        </div>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label>Statut</label>

                        <div class="form-control bg-light">



                            @include('includes.statut-demande')



                        </div>
                    </div>

                </div>

                <div class="row">

                    <div class="col-md-12 mb-3">
                        <label>Description</label>
                        <div class="form-control bg-light">
                            {{ $demande->description ?? 'Aucune description fournie' }}
                        </div>
                    </div>

                </div>


            </div>

        </div>

        {{-- D7 : motif de rejet ACTIF, déduit du journal des décisions (dernier
             événement = rejet, demande en préparation). Il disparaît dès la
             nouvelle soumission ; les anciens motifs restent dans l'historique. --}}
        @php
            $rejetActif = $demande->motifRejetActif();
        @endphp

        @if ($rejetActif)
            <div class="alert alert-danger mt-3">

                <strong>
                    Motif du rejet : ({{ $rejetActif->libelleEtape() }})
                </strong>

                <hr>

                {{ $rejetActif->motif }}

                <div class="small mt-2">
                    Rejet du @dateHeure($rejetActif->created_at)
                    par {{ $rejetActif->auteur ?? '—' }}
                </div>
                @if ($demande->statut === 'En attente gestionnaire')
                    {{-- D2 : le rejet final revient au gestionnaire, pas au demandeur. --}}
                    <div class="small mt-1">
                        La demande est revenue au gestionnaire : il corrige les quantités accordées puis la transmet
                        à nouveau au valideur final, ou la rejette vers le demandeur.
                    </div>
                @endif

            </div>
        @endif

        @if (auth()->user()->hasAnyRole(['Gestionnaire', 'Admin', 'SuperAdmin']))
            @if ($demande->validation_superieur || $demande->validation_gestionnaire || $demande->validation_finale)

                <div class="card mt-3 border-info">

                    <div class="card-header bg-info text-white">

                        Historique des validations

                    </div>

                    <div class="card-body">

                        <div class="row">

                            @if ($demande->validation_superieur)
                                <div class="col-md-6 mb-3">

                                    <label>Supérieur ayant validé</label>

                                    <div class="form-control bg-light">

                                        {{ $demande->superieur->prenom ?? '' }}
                                        {{ $demande->superieur->name ?? '' }}

                                    </div>

                                </div>

                                <div class="col-md-6 mb-3">

                                    <label>Date validation supérieur</label>

                                    <div class="form-control bg-light">

                                        @dateHeure($demande->horodatage('date_validation_superieur'))

                                    </div>

                                </div>
                            @endif

                            @if ($demande->validation_gestionnaire)
                                <div class="row">

                                    <div class="col-md-6 mb-3">

                                        <label>Gestionnaire ayant validé</label>

                                        <div class="form-control bg-light">

                                            {{ $demande->gestionnaire->prenom ?? '' }}
                                            {{ $demande->gestionnaire->name ?? '' }}

                                        </div>

                                    </div>

                                    <div class="col-md-6 mb-3">

                                        <label>Date validation gestionnaire</label>

                                        <div class="form-control bg-light">

                                            @dateHeure($demande->horodatage('date_validation_gestionnaire'))

                                        </div>

                                    </div>

                                </div>
                            @endif

                            @if ($demande->validation_finale)
                                <div class="row">

                                    <div class="col-md-6 mb-3">

                                        <label>Validateur final</label>

                                        <div class="form-control bg-light">

                                            {{ $demande->validateurFinal->prenom ?? '' }}
                                            {{ $demande->validateurFinal->name ?? '' }}

                                        </div>

                                    </div>

                                    <div class="col-md-6 mb-3">

                                        <label>Date validation finale</label>

                                        <div class="form-control bg-light">

                                            @dateHeure($demande->horodatage('date_validation_finale'))

                                        </div>

                                    </div>

                                </div>
                            @endif

                        </div>

                    </div>

                </div>

            @endif
        @endif



        {{-- @if ($demande->commentaire_reception)
            <div class="alert alert-info">

                <b>

                    Retour demandeur :

                </b>

                {{ $demande->commentaire_reception }}

            </div>
        @endif --}}

        @if ($demande->confirmation_reception)
            <div class="card mt-3">
                <div class="card-header bg-success text-white">
                    <strong>Réception de la demande</strong>
                </div>

                <div class="card-body">

                    <div class="row mb-2">
                        <div class="col-md-4 fw-bold">
                            Confirmée par :
                        </div>

                        <div class="col-md-8">
                            {{ optional($demande->receptionPar)->prenom }}
                            {{ optional($demande->receptionPar)->name }}
                        </div>
                    </div>

                    <div class="row mb-2">
                        <div class="col-md-4 fw-bold">
                            Date de réception :
                        </div>

                        <div class="col-md-8">
                            @dateHeure($demande->horodatage('date_reception'))
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 fw-bold">
                            Commentaire :
                        </div>

                        <div class="col-md-8">
                            {{ $demande->commentaire_reception }}
                        </div>
                    </div>

                </div>
            </div>
        @endif


        <!-- 🔥 AJOUT ARTICLE -->
        @if ($demande->user_id == auth()->id())
            <div class="card mt-4 shadow-sm">

                <div class="card-header bg-secondary text-white">
                    Ajouter un article
                </div>


                <div class="card-body">

                    @if (!$demande->validation_superieur)

                        <form method="POST" action="{{ route('article_demande.store') }}" data-ajout-article>
                            @csrf

                            <input type="hidden" name="demande_id" value="{{ $demande->ulid }}">

                            <div class="row">

                                <div class="col-md-6 mb-3">
                                    <label for="ajout_article_id">Article</label>
                                    {{-- Aucun article présélectionné : choix explicite obligatoire. --}}
                                    <select name="article_id" id="ajout_article_id" required
                                        class="form-control select2 @error('article_id') is-invalid @enderror"
                                        data-placeholder="Sélectionner un article..." data-recherche="toujours">
                                        <option value=""></option>
                                        @foreach ($articles as $article)
                                            <option value="{{ $article->id }}" @selected(old('article_id') == $article->id)>
                                                {{ $article->libelle }}
                                            </option>
                                        @endforeach

                                    </select>
                                    @error('article_id')
                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                    @enderror
                                    <small class="form-text text-muted" data-aide-article>Choisissez d’abord un article : la quantité devient ensuite saisissable.</small>
                                </div>

                                <div class="col-md-4 mb-3">
                                    <label for="ajout_quantite">Quantité</label>
                                    <input type="number" name="quantite" id="ajout_quantite" min="1" step="1" value="{{ old('quantite') }}"
                                        class="form-control @error('quantite') is-invalid @enderror" required data-apres-article>
                                    @error('quantite')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="col-md-2 mb-3 d-flex align-items-end">
                                    @if ($demande->user_id == auth()->id())
                                        <button type="submit" class="btn btn-success w-100" data-apres-article>
                                            Ajouter
                                        </button>
                                    @endif
                                </div>

                            </div>

                        </form>
                    @else
                        <div class="alert alert-warning">
                            ⚠️ Demande déjà validée — modification impossible
                        </div>

                    @endif

                </div>

            </div>
        @endif

        <!-- 🔥 LISTE DES ARTICLES -->
        <div class="card mt-4 shadow-sm">

            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                Articles demandés
                {{-- @if (!($estMesDemandes ?? false))
                    <div class="d-flex gap-2">
                        <!-- EXCEL -->
                        <a href="{{ route('articles-demandes.export.excel') }}" class="btn btn-success btn-sm">

                            <i class="fas fa-file-excel"></i>
                            Excel
                        </a>

                        <!-- CSV -->
                        <a href="{{ route('articles-demandes.export.csv') }}" class="btn btn-info btn-sm">

                            <i class="fas fa-file-csv"></i>
                            CSV
                        </a>
                    </div>
                @endif --}}


            </div>



            <div class="card-body">

                {{-- D1 : stock disponible pour le valideur final (et le gestionnaire), aux
                     étapes de décision seulement ; jamais pour le demandeur ni sur sa
                     propre demande (politiques decider*). --}}
                @php
                    $voirStock = ($demande->statut === 'En attente validation finale'
            && (auth()->user()->can('deciderFinale', $demande) || auth()->user()->can('deciderGestionnaire', $demande)))
        || ($demande->statut === 'En attente gestionnaire' && auth()->user()->can('deciderGestionnaire', $demande));
                @endphp
                <table class="table table-bordered table-striped">

                    <thead style="background-color: #c3c3ee;">
                        <tr>
                            <th>#</th>
                            <th>Article</th>
                            <th>Quantité demandée</th>
                            <th>Quantité accordée</th>
                            @if ($voirStock)
                                <th>Stock disponible</th>
                            @endif
                            <th width="120px">Actions</th>
                        </tr>
                    </thead>



                    <tbody>

                        @forelse($demande->articles as $key => $ligne)
                            <tr>

                                <td>{{ $key + 1 }}</td>

                                <td>{{ $ligne->article->libelle }}</td>

                                <td>{{ $ligne->quantite }}</td>

                                <td>

                                    {{-- D4 : une quantité accordée de 0 est une décision, affichée telle quelle. --}}
                                    @if (! is_null($ligne->quantite_accordee))
                                        <span class="badge bg-success">

                                            {{ $ligne->quantite_accordee }}

                                        </span>
                                    @else
                                        <span class="text-muted">

                                            -

                                        </span>
                                    @endif

                                </td>

                                @if ($voirStock)
                                    <td data-label="Stock disponible">
                                        <span @class(['badge', 'bg-danger' => ! is_null($ligne->quantite_accordee) && $ligne->article->stock_disponible < $ligne->quantite_accordee, 'bg-secondary' => is_null($ligne->quantite_accordee) || $ligne->article->stock_disponible >= $ligne->quantite_accordee])>{{ $ligne->article->stock_disponible }}</span>
                                    </td>
                                @endif



                                <td>

                                    @if (!$demande->validation_superieur && $demande->user_id == auth()->id())
                                        <form action="{{ route('article_demande.destroy', $ligne) }}" method="POST"
                                            style="display:inline-block">

                                            @csrf
                                            @method('DELETE')


                                            <button type="button" title="Supprimer" class="btn btn-danger btn-sm"
                                                onclick="confirmDelete(this.form)">
                                                <i class="fas fa-trash"></i>
                                            </button>

                                        </form>

                                        <button class="btn btn-warning btn-sm" data-bs-toggle="modal"
                                            data-bs-target="#editArticleDemande{{ $ligne->ulid }}" title="Modifier">

                                            <i class="fas fa-edit"></i>

                                        </button>
                                    @else
                                        <button class="btn btn-secondary btn-sm" disabled>
                                            <i class="fas fa-lock"></i>
                                        </button>
                                    @endif

                                    @role(['Gestionnaire'])
                                        @if ($demande->validation_gestionnaire && !$demande->validation_finale)
                                            <button class="btn btn-warning btn-sm" data-bs-toggle="modal"
                                                data-bs-target="#validationModal{{ $demande->ulid }}"
                                                title="Modifier quantité accordeé">

                                                <i class="fas fa-edit"></i>

                                            </button>
                                        @endif
                                    @endrole

                                    {{-- Modal modification article demandé --}}
                                    <div class="modal fade" id="editArticleDemande{{ $ligne->ulid }}" tabindex="-1">

                                        <div class="modal-dialog">

                                            <div class="modal-content">

                                                <div class="modal-header">

                                                    <h5>Modifier article demandé</h5>

                                                </div>

                                                <form action="{{ route('article-demandes.update', $ligne) }}"
                                                    method="POST">

                                                    @csrf
                                                    @method('PUT')

                                                    <div class="modal-body">

                                                        <div class="mb-3">

                                                            <label>Article</label>

                                                            <select name="article_id" class="form-control article-select2"
                                                                required>

                                                                {{-- D2 : l'article actuel de la ligne reste toujours proposé et
                                                                     présélectionné, même s'il ne figure plus au catalogue. --}}
                                                                @php
                                                                    $optionsLigne = $articles->contains('id', $ligne->article_id)
                                                                        ? $articles
                                                                        : $articles->concat([$ligne->article]);
                                                                @endphp
                                                                @foreach ($optionsLigne as $article)
                                                                    <option value="{{ $article->id }}"
                                                                        {{ $ligne->article_id == $article->id ? 'selected' : '' }}>
                                                                        {{ $article->libelle }}
                                                                    </option>
                                                                @endforeach

                                                            </select>

                                                        </div>

                                                        <div class="mb-3">

                                                            <label>Quantité</label>

                                                            <input type="number" name="quantite" class="form-control"
                                                                value="{{ $ligne->quantite }}" min="1" required>

                                                        </div>

                                                    </div>

                                                    <div class="modal-footer">

                                                        <button type="submit" class="btn btn-primary">

                                                            Enregistrer

                                                        </button>

                                                    </div>

                                                </form>

                                            </div>

                                        </div>

                                    </div>
                                    {{-- Debut modification quantité accordée --}}
                                    {{-- D3 : fenêtre (avec le stock disponible) rendue seulement pour le
                                         gestionnaire qui peut l'ouvrir, une seule fois ; jamais transmise
                                         au demandeur. --}}
                                    @if ($loop->first && auth()->user()->hasRole('Gestionnaire') && $demande->validation_gestionnaire && !$demande->validation_finale)
                                    <div class="modal fade" id="validationModal{{ $demande->ulid }}" tabindex="-1">

                                        <div class="modal-dialog modal-lg">

                                            <div class="modal-content">

                                                <div class="modal-header bg-success text-white">

                                                    <h5>

                                                        Modifier la quantité accordée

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
                                                        <div class="mb-3">
                                                            <label>Motif de la modification des quantités déjà accordées</label>
                                                            <textarea name="motif_modification" class="form-control" rows="3" maxlength="1000"
                                                                placeholder="Obligatoire si une quantité déjà accordée est modifiée"></textarea>
                                                        </div>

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
                                    @endif
                                    {{-- Fin modification quantité accordée --}}

                                </td>

                            </tr>

                        @empty

                            <tr>
                                <td colspan="{{ $voirStock ? 6 : 5 }}" class="text-center">
                                    Aucun article ajouté
                                </td>
                            </tr>
                        @endforelse

                    </tbody>



                </table>

                {{-- E1.1 : « Soumettre la demande » est désormais dans la zone d'actions, sous ce tableau. --}}


            </div>



        </div>

        {{-- E1.1 : actions autorisées APRÈS le tableau des articles (A3, A5, E1.3). --}}
        @include('demandes.partials.actions_decision')

        {{-- D6 et D9 : historique des décisions, visible par toute personne
             autorisée à consulter cette demande (contrôle serveur de la fiche). --}}
        <div class="card mt-4 shadow-sm">

            <div class="card-header bg-secondary text-white">
                Historique des décisions
            </div>

            <div class="card-body">

                @if ($demande->historique->isEmpty())
                    <p class="text-muted mb-0">Aucune décision enregistrée dans le journal pour cette demande.</p>
                @else
                    <table class="table table-bordered table-striped">

                        <thead style="background-color: #c3c3ee;">
                            <tr>
                                <th>Date</th>
                                <th>Étape</th>
                                <th>Décision</th>
                                <th>Auteur</th>
                                <th>Statut</th>
                                <th>Motif / détails</th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($demande->historique as $evenement)
                                <tr>
                                    <td>@dateHeure($evenement->created_at)</td>
                                    <td>{{ $evenement->libelleEtape() }}</td>
                                    <td>{{ $evenement->libelleAction() }}</td>
                                    <td>{{ $evenement->auteur ?? '—' }}</td>
                                    <td>
                                        {{ $evenement->statut_avant ?? '—' }} → {{ $evenement->statut_apres ?? '—' }}
                                    </td>
                                    <td>
                                        @if ($evenement->motif)
                                            {{ $evenement->motif }}
                                        @endif

                                        @if (in_array($evenement->action, ['validation_gestionnaire', 'modification_quantites'], true) && !empty($evenement->donnees['lignes']))
                                            <ul class="mb-0 ps-3">
                                                @foreach ($evenement->donnees['lignes'] as $l)
                                                    <li>
                                                        {{ $l['article'] ?? 'Article' }} : accordée
                                                        {{ $l['avant'] ?? '—' }} → {{ $l['apres'] }}
                                                        (demandée {{ $l['quantite_demandee'] }})
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @elseif ($evenement->action === 'modification_lignes' && is_array($evenement->donnees))
                                            {{-- E2 (M-01) : ligne modifiée après la soumission --}}
                                            @php
                                                $av = $evenement->donnees['avant'] ?? null;
                                                $ap = $evenement->donnees['apres'] ?? null;
                                                $operation = $evenement->donnees['operation'] ?? '';
                                            @endphp
                                            <span>
                                                @if ($operation === 'ajout')
                                                    Ajout : {{ $ap['article'] ?? 'Article' }} ({{ $ap['quantite'] ?? '—' }})
                                                @elseif ($operation === 'retrait')
                                                    Retrait : {{ $av['article'] ?? 'Article' }} ({{ $av['quantite'] ?? '—' }})
                                                @else
                                                    Modification : {{ $av['article'] ?? 'Article' }} ({{ $av['quantite'] ?? '—' }}) → {{ $ap['article'] ?? 'Article' }} ({{ $ap['quantite'] ?? '—' }})
                                                @endif
                                            </span>
                                        @elseif ($evenement->action === 'modification_entete' && !empty($evenement->donnees['champs']))
                                            {{-- Arbitrage métier : en-tête modifié après la soumission --}}
                                            <ul class="mb-0 ps-3">
                                                @foreach ($evenement->donnees['champs'] as $c)
                                                    <li class="text-break">
                                                        {{ $c['libelle'] ?? $c['champ'] }} :
                                                        « {{ \Illuminate\Support\Str::limit((string) ($c['avant'] ?? ''), 200) ?: '—' }} »
                                                        → « {{ \Illuminate\Support\Str::limit((string) ($c['apres'] ?? ''), 200) ?: '—' }} »
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @elseif ($evenement->action === 'livraison' && !empty($evenement->donnees['lignes']))
                                            <ul class="mb-0 ps-3">
                                                @foreach ($evenement->donnees['lignes'] as $l)
                                                    <li>{{ $l['article'] ?? 'Article' }} : {{ $l['quantite_livree'] }} livré(s)</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>

                    </table>
                @endif

                {{-- D10 : motifs saisis avant le journal, conservés et consultables,
                     jamais présentés comme un rejet en cours. --}}
                @php
                    $motifsAnciens = collect([
                        'Supérieur hiérarchique' => $demande->commentaire_superieur,
                        'Gestionnaire' => $demande->commentaire_gestionnaire,
                        'Valideur final' => $demande->commentaire_validation_finale,
                    ])->filter();
                @endphp

                @if ($motifsAnciens->isNotEmpty() && ! $demande->historique->contains(fn ($e) => $e->estUnRejet()))
                    <div class="text-muted small mt-2">
                        Motifs enregistrés avant la mise en place du journal (auteur et date non disponibles) :
                        <ul class="mb-0 ps-3">
                            @foreach ($motifsAnciens as $niveau => $texte)
                                <li>{{ $niveau }} : {{ $texte }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

            </div>

        </div>

    </div>

@endsection
