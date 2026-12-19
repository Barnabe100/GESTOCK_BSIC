@extends('includes.master')

@section('title', 'Liste des commandes')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <!-- HEADER -->
            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                <h5 class="mb-0">Liste des commandes</h5>

                <div class="d-flex gap-2">
                    <!-- EXCEL -->
                    {{-- Arbitrage A : le Consultant exporte les commandes réceptionnées (filtre serveur) --}}
                    @can('voir-commandes')
                    <a href="{{ route('commandes.export.excel') }}" class="btn btn-success btn-sm">

                        <i class="fas fa-file-excel"></i>
                        Excel
                    </a>

                    <!-- CSV -->
                    <a href="{{ route('commandes.export.csv') }}" class="btn btn-info btn-sm">

                        <i class="fas fa-file-csv"></i>
                        CSV
                    </a>
                    @endcan
                    @hasanyrole('Gestionnaire|SuperAdmin')
                        <a href="{{ route('commandes.create') }}" class="btn btn-light btn-sm">
                            + Ajouter
                        </a>
                    @endhasanyrole
                </div>

            </div>

            <!-- BODY -->
            <div class="card-body">

                @if (! $avecOnglets)
                    {{-- Consultant : liste unique des commandes réceptionnées (inchangée). --}}
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped datatable">
                            <thead style="background-color: #c3c3ee;">
                                <tr>
                                    <th>#</th>
                                    <th>Numéro BC</th>
                                    <th>Fournisseur</th>
                                    <th>Date</th>
                                    <th>Validation</th>
                                    <th>Reception</th>
                                    <th width="220px">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($commandes as $commande)
                                    @include('commandes.partials.ligne', ['commande' => $commande, 'numero' => $loop->iteration])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    {{-- Lot E4 : onglets de suivi selon la dernière décision du Validateur commande
                         (filtres serveur, une commande dans un seul onglet). --}}
                    @php
                        $nbRejetees = $preparateur ? $onglets['rejetees']->count() : $rejeteesResume->count();
                    @endphp
                    <ul class="nav nav-pills mb-3" id="onglets-commandes" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="a-traiter-tab" data-bs-toggle="pill" data-bs-target="#a-traiter" type="button">
                                À traiter <span class="badge bg-warning text-dark ms-1" data-compteur="a_traiter">{{ $onglets['a_traiter']->count() }}</span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="validees-tab" data-bs-toggle="pill" data-bs-target="#validees" type="button">
                                Validées <span class="badge bg-success ms-1" data-compteur="validees">{{ $onglets['validees']->count() }}</span>
                            </button>
                        </li>
                        {{-- Lot I (A-20) : commandes soldées ou annulées --}}
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="cloturees-tab" data-bs-toggle="pill" data-bs-target="#cloturees" type="button">
                                Clôturées <span class="badge bg-dark ms-1" data-compteur="cloturees">{{ $onglets['cloturees']->count() }}</span>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="rejetees-tab" data-bs-toggle="pill" data-bs-target="#rejetees" type="button">
                                Rejetées <span class="badge bg-danger ms-1" data-compteur="rejetees">{{ $nbRejetees }}</span>
                            </button>
                        </li>
                        @if ($preparateur)
                            {{-- Brouillons jamais soumis : visibles des seuls préparateurs (C1). --}}
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="preparation-tab" data-bs-toggle="pill" data-bs-target="#preparation" type="button">
                                    En préparation <span class="badge bg-secondary ms-1" data-compteur="preparation">{{ $onglets['preparation']->count() }}</span>
                                </button>
                            </li>
                        @endif
                    </ul>

                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="a-traiter" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped datatable">
                            <thead style="background-color: #c3c3ee;">
                                <tr>
                                    <th>#</th>
                                    <th>Numéro BC</th>
                                    <th>Fournisseur</th>
                                    <th>Date</th>
                                    <th>Validation</th>
                                    <th>Reception</th>
                                    <th width="220px">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($onglets['a_traiter'] as $commande)
                                    @include('commandes.partials.ligne', ['commande' => $commande, 'numero' => $loop->iteration])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                        </div>
                        <div class="tab-pane fade" id="validees" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped datatable">
                            <thead style="background-color: #c3c3ee;">
                                <tr>
                                    <th>#</th>
                                    <th>Numéro BC</th>
                                    <th>Fournisseur</th>
                                    <th>Date</th>
                                    <th>Validation</th>
                                    <th>Reception</th>
                                    <th width="220px">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($onglets['validees'] as $commande)
                                    @include('commandes.partials.ligne', ['commande' => $commande, 'numero' => $loop->iteration])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                        </div>
                        <div class="tab-pane fade" id="cloturees" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped datatable">
                            <thead style="background-color: #c3c3ee;">
                                <tr>
                                    <th>#</th>
                                    <th>Numéro BC</th>
                                    <th>Fournisseur</th>
                                    <th>Date</th>
                                    <th>Validation</th>
                                    <th>Reception</th>
                                    <th width="220px">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($onglets['cloturees'] as $commande)
                                    @include('commandes.partials.ligne', ['commande' => $commande, 'numero' => $loop->iteration])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                        </div>
                        <div class="tab-pane fade" id="rejetees" role="tabpanel">
                            @if ($preparateur)
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped datatable">
                            <thead style="background-color: #c3c3ee;">
                                <tr>
                                    <th>#</th>
                                    <th>Numéro BC</th>
                                    <th>Fournisseur</th>
                                    <th>Date</th>
                                    <th>Validation</th>
                                    <th>Reception</th>
                                    <th width="220px">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($onglets['rejetees'] as $commande)
                                    @include('commandes.partials.ligne', ['commande' => $commande, 'numero' => $loop->iteration])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                            @else
                                {{-- Validateur commande : résumé de la décision, sans accès au contenu (C1). --}}
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped datatable">
                                        <thead style="background-color: #c3c3ee;">
                                            <tr>
                                                <th>#</th>
                                                <th>Numéro BC</th>
                                                <th>Fournisseur</th>
                                                <th>Rejetée le</th>
                                                <th>Par</th>
                                                <th>Motif</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($rejeteesResume as $commande)
                                                <tr>
                                                    <td>{{ $loop->iteration }}</td>
                                                    <td>{{ $commande->numero_bon_commande }}</td>
                                                    <td>{{ $commande->fournisseur->nom ?? '' }}</td>
                                                    <td data-order="{{ $commande->dernierRejet?->created_at }}">@dateHeure($commande->dernierRejet?->created_at)</td>
                                                    <td>{{ $commande->dernierRejet?->auteur ?? '—' }}</td>
                                                    <td>{{ $commande->dernierRejet?->motif }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                    <small class="text-muted">Commandes revenues au gestionnaire pour correction ; elles reviennent dans « À traiter » dès leur nouvelle soumission.</small>
                                </div>
                            @endif
                        </div>
                        @if ($preparateur)
                            <div class="tab-pane fade" id="preparation" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped datatable">
                            <thead style="background-color: #c3c3ee;">
                                <tr>
                                    <th>#</th>
                                    <th>Numéro BC</th>
                                    <th>Fournisseur</th>
                                    <th>Date</th>
                                    <th>Validation</th>
                                    <th>Reception</th>
                                    <th width="220px">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($onglets['preparation'] as $commande)
                                    @include('commandes.partials.ligne', ['commande' => $commande, 'numero' => $loop->iteration])
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                            </div>
                        @endif
                    </div>

                    {{-- E3 : fenêtre de rejet unique, renseignée au clic (même route que le détail). --}}
                    @include('commandes.partials.rejet_modal', ['commande' => null])
                @endif

            </div>

        </div>

    </div>

@endsection

@push('scripts')
    <script>
        $(document).on('click', '.btn-rejet-commande', function() {
            $('#formRejetCommande').attr('action', $(this).data('url'));
            $('#rejetCommandeNumero').text($(this).data('numero'));
            $('#motif-rejet-commande').val('');
        });
    </script>
@endpush
