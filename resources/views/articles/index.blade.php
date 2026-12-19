@extends('includes.master')

@section('title', 'Liste des articles')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            {{-- {{ $article->cmp }} --}}

            <!-- HEADER -->
            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                <h5 class="mb-0">Liste des articles</h5>

                <div class="d-flex gap-2">

                    <!-- EXCEL -->
                    <a href="{{ route('articles.export.excel') }}" class="btn btn-success btn-sm">

                        <i class="fas fa-file-excel"></i>
                        Excel
                    </a>

                    <!-- CSV -->
                    <a href="{{ route('articles.export.csv') }}" class="btn btn-info btn-sm">

                        <i class="fas fa-file-csv"></i>
                        CSV
                    </a>

                    <a href="{{ route('articles.create') }}" class="btn btn-light btn-sm">
                        + Ajouter
                    </a>
                </div>
            </div>

            <!-- BODY -->
            <div class="card-body">

                <div class="table-responsive">
                    <table class="table table-bordered table-striped datatable">

                        <thead style="background-color: #c3c3ee;">
                            <tr>
                                <th>#</th>
                                <th>Code</th>
                                <th>Libellé</th>
                                <th>Catégorie</th>
                                <th>Type article</th>
                                <th>Paramétrage</th>
                                {{-- <th>Prix</th>
                                <th>Stock disponible</th>
                                <th>Statut stock</th> --}}

                                <th width="180px">Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            {{-- B2 : ligne compacte (balisage minimal, aucune fenêtre ni formulaire par article).
                                 La mise au rebut et la suppression utilisent une fenêtre et un formulaire uniques. --}}
                            @foreach ($articles as $key => $article)
                                @php
                                    $nonParametre = is_null($article->prix_unitaire) || is_null($article->stock_initial) || is_null($article->stock_securite);
                                @endphp
                                <tr>
                                    <td>{{ $key + 1 }}</td>
                                    <td>{{ $article->code }}</td>
                                    <td>{{ $article->libelle }}</td>
                                    <td>{{ $article->categorie->libelle ?? '' }}</td>
                                    <td>{{ $article->typeArticle->libelle ?? '' }}</td>
                                    <td class="text-center" data-order="{{ $nonParametre ? 0 : 1 }}"><span class="badge {{ $nonParametre ? 'bg-danger' : 'bg-success' }}" title="{{ $nonParametre ? 'Non paramétré' : 'Paramétré' }}"><i class="fas {{ $nonParametre ? 'fa-times-circle' : 'fa-check-circle' }}"></i></span></td>
                                    <td class="text-nowrap"><a href="#" class="btn btn-primary btn-sm btn-stock" data-bs-toggle="modal" data-bs-target="#stockModal" data-url="{{ route('articles.update', $article->id) }}" data-id="{{ $article->id }}" data-code="{{ $article->code }}" data-libelle="{{ $article->libelle }}" data-categorie="{{ optional($article->categorie)->libelle }}" data-type="{{ optional($article->typeArticle)->libelle }}" data-prix="{{ $article->prix_unitaire }}" data-stockinitial="{{ $article->stock_initial }}" data-stock="{{ $article->stock_disponible }}" data-securite="{{ $article->stock_securite }}" data-mouvements="{{ (int) $article->mouvements_count }}" title="Poursuivre ..."><i class="fas fa-cog"></i></a>
                                        <a href="{{ route('articles.show', $article->id) }}" title="Détail" class="btn btn-info btn-sm"><i class="fas fa-eye"></i></a>
                                        <a href="{{ route('articles.edit', $article->id) }}" title="Editer" class="btn btn-warning btn-sm"><i class="fas fa-edit"></i></a>
                                        <button type="button" class="btn btn-secondary btn-sm btn-rebut" data-bs-toggle="modal" data-bs-target="#rebutModal" data-url="{{ route('articles.rebut', $article->id) }}" data-libelle="{{ $article->code }} — {{ $article->libelle }}" data-stock="{{ $article->stock_disponible }}" title="Mise au rebut"><i class="fas fa-archive"></i></button>
                                        <button type="button" title="Archiver" class="btn btn-danger btn-sm btn-supprimer" data-url="{{ route('articles.destroy', $article->id) }}"><i class="fas fa-trash"></i></button></td>
                                </tr>
                            @endforeach
                        </tbody>

                    </table>
                </div>

            </div>

        </div>

    </div>


    <!-- ===================== MODAL MISE AU REBUT (unique, B2) ===================== -->
    {{-- B2 : remplace les fenêtres générées pour chaque article (1 par ligne).
         Le bouton « Valider » est désormais DANS le formulaire (il en était sorti). --}}
    <div class="modal fade" id="rebutModal" tabindex="-1" aria-labelledby="rebutModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title" id="rebutModalLabel">Mise au rebut</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="formRebut" action="#" method="POST">
                    @csrf
                    @method('PUT')
                    <div class="modal-body">
                        <p class="mb-2"><strong id="rebutArticle"></strong><br>
                            <small class="text-muted">Stock disponible : <span id="rebutStock"></span></small></p>
                        <label for="rebutQuantite">Quantité</label>
                        <input type="number" id="rebutQuantite" name="quantite" min="1" class="form-control" required>
                        {{-- H3 (D-02) : date du jour imposée par le serveur, affichée à titre informatif (non transmise). --}}
                        <label class="mt-2" for="rebutDate">Date rebut</label>
                        <input type="date" id="rebutDate" class="form-control" value="{{ date('Y-m-d') }}" disabled aria-describedby="rebutDateAide">
                        <small id="rebutDateAide" class="text-muted">La mise au rebut est enregistrée à la date du jour.</small>
                        <label class="mt-2" for="rebutMotif">Motif</label>
                        <textarea id="rebutMotif" name="motif" class="form-control" required></textarea>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button type="submit" class="btn btn-danger">Valider</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- B2 : formulaire de suppression unique (action renseignée au clic, confirmation conservée). --}}
    <form id="formSuppressionArticle" action="#" method="POST" class="d-none">
        @csrf
        @method('DELETE')
        <input type="hidden" name="motif_archivage" value="">
    </form>

    <!-- ===================== MODAL GESTION DU STOCK ===================== -->

    <div class="modal fade" id="stockModal" tabindex="-1" aria-labelledby="stockModalLabel" aria-hidden="true">

        <div class="modal-dialog modal-lg modal-dialog-centered">

            <div class="modal-content">

                <!-- HEADER -->
                <div class="modal-header bg-primary text-white">

                    <h5 class="modal-title" id="stockModalLabel">

                        <i class="fas fa-boxes"></i>

                        Gestion du stock

                    </h5>

                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal">
                    </button>

                </div>

                <!-- BODY -->
                <form id="formStock" method="POST">

                    @csrf
                    @method('PUT')

                    <div class="modal-body">

                        <input type="hidden" id="articleId">
                        <input type="hidden" id="modeStock">

                        <!-- ====================================================== -->
                        <!-- INFORMATIONS ARTICLE -->
                        <!-- ====================================================== -->

                        <div class="card border-secondary shadow-sm mb-4">

                            <div class="card-header bg-secondary text-white">

                                <i class="fas fa-info-circle"></i>

                                Informations de l'article

                            </div>

                            <div class="card-body">

                                <div class="row">

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Code

                                        </label>

                                        <input type="text" id="infoCode" class="form-control bg-light" readonly>

                                    </div>

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Libellé

                                        </label>

                                        <input type="text" id="infoLibelle" class="form-control bg-light" readonly>

                                    </div>

                                </div>

                                <div class="row">

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Catégorie

                                        </label>

                                        <input type="text" id="infoCategorie" class="form-control bg-light" readonly>

                                    </div>

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Type d'article

                                        </label>

                                        <input type="text" id="infoType" class="form-control bg-light" readonly>

                                    </div>

                                </div>

                            </div>

                        </div>

                        <!-- ====================================================== -->
                        <!-- INFORMATIONS STOCK -->
                        <!-- ====================================================== -->

                        <div class="card border-success shadow-sm">

                            <div class="card-header bg-success text-white">

                                <i class="fas fa-warehouse"></i>

                                Informations de stock

                            </div>

                            <div class="card-body">

                                <div class="row">

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Prix unitaire

                                        </label>

                                        <input type="number" id="prixUnitaire" name="prix_unitaire"
                                            class="form-control">

                                    </div>

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Stock initial

                                        </label>

                                        {{-- Stock initial négatif interdit (décision d'audit) ; une valeur
                                             négative existante reste affichée et se régularise par la voie tracée. --}}
                                        <input type="number" id="stockInitial" name="stock_initial" min="0" step="1"
                                            class="form-control">
                                        {{-- H2b : verrouillé dès le premier mouvement ou en cas d'écart ;
                                             le serveur refuse de toute façon la modification. --}}
                                        <small id="stockInitialVerrou" class="form-text text-muted d-none"></small>

                                    </div>

                                </div>

                                <div class="row">

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Stock disponible

                                        </label>

                                        {{-- H2b (C-01) : lecture seule et non transmis ; il n'évolue que par
                                             les mouvements et l'inventaire (refus explicite côté serveur). --}}
                                        <input type="number" id="stockDisponible"
                                            class="form-control bg-light" readonly disabled>
                                        <small class="form-text text-muted">Non modifiable : il évolue uniquement par les mouvements de stock et l’inventaire.</small>

                                    </div>

                                    <div class="col-md-6 mb-3">

                                        <label class="form-label">

                                            Stock de sécurité

                                        </label>

                                        <input type="number" id="stockSecurite" name="stock_securite"
                                            class="form-control">

                                    </div>

                                </div>

                            </div>

                        </div>

                    </div>

                    <!-- FOOTER -->

                    <div class="modal-footer">

                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            Fermer
                        </button>

                        <button type="submit" id="btnStock" class="btn btn-success">
                            Ajouter
                        </button>

                    </div>

                </form>

            </div>

        </div>

    </div>
@endsection


@push('scripts')
    <script>
        $(document).ready(function() {

            // B2 : gestionnaire délégué. DataTables retire du document les lignes
            // des autres pages : un gestionnaire posé ligne par ligne ne les voyait pas.
            $(document).on('click', '.btn-rebut', function() {
                $('#formRebut').attr('action', $(this).data('url'));
                $('#rebutArticle').text($(this).data('libelle'));
                $('#rebutStock').text($(this).data('stock'));
                $('#rebutQuantite').val('').attr('max', $(this).data('stock'));
                $('#rebutMotif').val('');
            });

            $(document).on('click', '.btn-supprimer', function() {
                const form = document.getElementById('formSuppressionArticle');
                form.action = $(this).data('url');
                confirmArchivage(form, 'Archiver l’article');
            });

            $(document).on('click', '.btn-stock', function() {

                let url = $(this).data('url');
                let id = $(this).data('id');

                let code = $(this).data('code');
                let libelle = $(this).data('libelle');
                let categorie = $(this).data('categorie');
                let type = $(this).data('type');

                let prix = $(this).data('prix');
                let stockInitial = $(this).data('stockinitial');
                let stockDisponible = $(this).data('stock');
                let stockSecurite = $(this).data('securite');

                // Action du formulaire
                $('#formStock').attr('action', url);

                // Informations article
                $('#articleId').val(id);
                $('#infoCode').val(code);
                $('#infoLibelle').val(libelle);
                $('#infoCategorie').val(categorie);
                $('#infoType').val(type);

                // Informations stock
                $('#prixUnitaire').val(prix);
                $('#stockInitial').val(stockInitial);
                // Valeur négative existante (à régulariser) : conservée telle quelle, sans nouvelle saisie négative.
                $('#stockInitial').attr('min', Math.min(0, parseInt(stockInitial, 10) || 0));
                $('#stockDisponible').val(stockDisponible);
                $('#stockSecurite').val(stockSecurite);

                // H2b : stock initial modifiable seulement sans mouvement et sans écart.
                let nbMouvements = parseInt($(this).data('mouvements'), 10) || 0;
                let ecart = (parseInt(stockDisponible, 10) || 0) !== (parseInt(stockInitial, 10) || 0);
                let verrou = '';
                if (nbMouvements > 0) {
                    verrou = 'Non modifiable : l’article a déjà des mouvements. Une correction passe par un inventaire.';
                } else if (ecart) {
                    verrou = 'Non modifiable : le stock disponible diffère du stock initial. Corrigez l’écart par un inventaire.';
                }
                $('#stockInitial').prop('readonly', verrou !== '');
                $('#stockInitialVerrou').text(verrou).toggleClass('d-none', verrou === '');

                // Bouton Ajouter / Modifier
                if (prix == null || prix == '' || prix == 0) {

                    $('#modeStock').val('create');

                    $('#btnStock')
                        .removeClass('btn-warning')
                        .addClass('btn-success')
                        .html('<i class="fas fa-plus-circle"></i> Ajouter');

                } else {

                    $('#modeStock').val('update');

                    $('#btnStock')
                        .removeClass('btn-success')
                        .addClass('btn-warning')
                        .html('<i class="fas fa-edit"></i> Modifier');

                }

            });

        });
    </script>
@endpush
