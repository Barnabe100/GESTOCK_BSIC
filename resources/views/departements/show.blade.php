@extends('includes.master')

@section('title', 'Détail département')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Détail du département</h5>
                <a href="{{ route('departements.index') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-arrow-left"></i> Retour
                </a>
            </div>

            <div class="card-body">

                <div class="row">
                    <x-champ-lecture label="Code" col="col-md-4">{{ $departement->code }}</x-champ-lecture>
                    <x-champ-lecture label="Nom" col="col-md-8">{{ $departement->nom }}</x-champ-lecture>
                </div>

                <div class="row">
                    <x-champ-lecture label="Agence" col="col-md-12">{{ $departement->agence->nom ?? '' }}</x-champ-lecture>
                </div>

                <x-actions-fiche :retour="route('departements.index')" :modifier="route('departements.edit', $departement->id)" />

            </div>
        </div>
    </div>

@endsection
