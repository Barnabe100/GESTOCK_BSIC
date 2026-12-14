@extends('includes.master')

@section('title', 'Détail type d\'article')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <!-- HEADER -->
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">

                <h5 class="mb-0">
                    Détail du type d'article
                </h5>

                <a href="{{ route('type-articles.index') }}" class="btn btn-light btn-sm">

                    Retour

                </a>

            </div>

            <!-- BODY -->
            <div class="card-body">

                {{-- Lot G : même disposition que le formulaire. --}}
                <div class="row">
                    <x-champ-lecture label="Code" col="col-md-4">{{ $typeArticle->code }}</x-champ-lecture>
                    <x-champ-lecture label="Libellé" col="col-md-8">{{ $typeArticle->libelle }}</x-champ-lecture>
                    <x-champ-lecture label="Description" col="col-md-12" :multiligne="true">{{ $typeArticle->description ?? 'Aucune description' }}</x-champ-lecture>
                </div>

                {{-- Condition d'affichage de « Modifier » inchangée. --}}
                @can('gerer-type-article')
                    <x-actions-fiche :retour="route('type-articles.index')" :modifier="route('type-articles.edit', $typeArticle->id)" />
                @else
                    <x-actions-fiche :retour="route('type-articles.index')" />
                @endcan

            </div>
        </div>
    </div>
@endsection
