@extends('includes.master')

@section('title', 'Dashboard')

@section('content')

    {{--
        Tableaux de bord par profil (dossier de validation, version 4).
        Les données de $d sont calculées côté serveur pour l'espace actif
        seulement, après contrôle du rôle et des capacités (Q1-P1).
    --}}
    <div class="container-fluid mt-4">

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
