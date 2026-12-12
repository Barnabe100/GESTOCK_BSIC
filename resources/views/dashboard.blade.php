@extends('includes.master')

@section('title', 'Dashboard')

@push('styles')
    {{--
        Présentation compacte des tableaux de bord : aucune zone de défilement
        interne, cartes d'une même rangée à hauteur égale, tableaux empilés en
        blocs sur mobile. Couleurs, typographie et composants Bootstrap inchangés.
    --}}
    <style>
        .tdb .card-body { padding: .75rem 1rem; }
        .tdb .card-header { padding: .5rem 1rem; }
        .tdb .table { margin-bottom: .25rem; }
        .tdb .rangee > [class*="col"] { display: flex; flex-direction: column; margin-bottom: 1rem; }
        .tdb .rangee > [class*="col"] > .card { flex: 1 1 auto; margin-bottom: 0 !important; }
        .tdb .tronque { display: inline-block; max-width: 14rem; vertical-align: bottom; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .tdb .voir-tout { font-size: .875rem; }
        /* A4 : la dernière action passe à la ligne au lieu de déborder. */
        .tdb .derniere-action { max-width: 16rem; white-space: normal; }
        .tdb .derniere-action .libelle-action { overflow-wrap: anywhere; }
        .tdb svg { max-height: 220px; }
        @media (max-width: 575.98px) {
            .tdb .table-empilable thead { display: none; }
            .tdb .table-empilable, .tdb .table-empilable tbody, .tdb .table-empilable tr, .tdb .table-empilable td { display: block; width: 100%; }
            .tdb .table-empilable tr { border-bottom: 2px solid #dee2e6; padding: .25rem 0; }
            .tdb .table-empilable td { border: 0; padding: .15rem .25rem; display: flex; justify-content: space-between; gap: .75rem; text-align: right; }
            .tdb .table-empilable td::before { content: attr(data-label); font-weight: 600; text-align: left; }
            .tdb .table-empilable td[colspan] { justify-content: center; }
            .tdb .table-empilable td[colspan]::before { content: none; }
            .tdb .tronque { max-width: 11rem; }
            .tdb .derniere-action { max-width: none; flex-wrap: wrap; }
        }
    </style>
@endpush

@section('content')

    {{--
        Tableaux de bord par profil (dossier de validation, version 4).
        Les données de $d sont calculées côté serveur pour l'espace actif
        seulement, après contrôle du rôle et des capacités (Q1-P1).
    --}}
    <div class="container-fluid mt-4 tdb">

        @if (count($onglets) > 1 || ! $aEspaceDemandeur)
            {{-- Q1 : espaces autorisés ; un onglet ne confère aucun droit. --}}
            <ul class="nav nav-tabs mb-2" id="espaces-tableau-de-bord">
                @foreach ($onglets as $onglet)
                    <li class="nav-item">
                        <a class="nav-link {{ $onglet['actif'] ? 'active' : '' }}"
                            href="{{ route('dashboard', ['espace' => $onglet['espace']]) }}">
                            {{ $onglet['libelle'] }}
                            @if ($onglet['compteur'])
                                <span class="badge bg-danger ms-1">{{ $onglet['compteur'] }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
                @unless ($aEspaceDemandeur)
                    <li class="nav-item">
                        <a class="nav-link" href="{{ route('mes.demandes') }}">Mes demandes</a>
                    </li>
                @endunless
            </ul>
        @endif

        @if ($mesDemandes !== null)
            {{-- Q1 : synthèse personnelle, limitée aux demandes de l'utilisateur. --}}
            <div class="card shadow-sm border-0 mb-3" id="synthese-mes-demandes">
                <div class="card-body py-2">
                    <strong class="text-primary">Mes demandes</strong>
                    · {{ $mesDemandes['preparation'] }} en préparation
                    @if ($mesDemandes['rejets'])
                        (dont {{ $mesDemandes['rejets'] }} à corriger)
                    @endif
                    · {{ $mesDemandes['validation'] }} en validation
                    · {{ $mesDemandes['reception'] }} à réceptionner
                    · <a href="{{ $aEspaceDemandeur ? route('dashboard', ['espace' => 'demandeur']) : route('mes.demandes') }}">ouvrir</a>
                </div>
            </div>
        @endif

        @if ($espace)
            @include('tableaux-de-bord.' . $espace, ['d' => $d])
        @else
            <div class="alert alert-info">
                Aucun tableau de bord n’est associé à vos rôles. Vos demandes restent accessibles depuis
                <a href="{{ route('mes.demandes') }}">Mes demandes</a>.
            </div>
        @endif

    </div>

@endsection
