@extends('includes.master')

@section('title', 'Détail catégorie')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Détail de la catégorie</h5>
                <a href="{{ route('categories.index') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-arrow-left"></i> Retour
                </a>
            </div>

            <div class="card-body">

                {{-- Lot F : le code n’est plus affiché. --}}
                <div class="row">
                    <x-champ-lecture label="Libellé" col="col-md-12">{{ $categorie->libelle }}</x-champ-lecture>
                    <x-champ-lecture label="Description" col="col-md-12" :multiligne="true">{{ $categorie->description ?? 'Aucune description' }}</x-champ-lecture>
                </div>

                {{-- Condition d'affichage de « Modifier » inchangée. --}}
                @can('categorie-manage')
                    <x-actions-fiche :retour="route('categories.index')" :modifier="route('categories.edit', $categorie->id)" />
                @else
                    <x-actions-fiche :retour="route('categories.index')" />
                @endcan

            </div>
        </div>
    </div>

@endsection
